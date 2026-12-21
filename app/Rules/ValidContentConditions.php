<?php

namespace App\Rules;

use App\Enums\FilterMode;
use App\Support\ConditionReferences;
use App\Support\ContentConditions;
use App\Support\Tenant;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Checks the conditional sections of an email body: the HTML structure, the
 * shape and the caps of each condition, the filter checks of
 * AudienceFilters, and each tag, list, topic and segment in the client.
 * With a $refusal, the field cannot have a section (blocks and templates).
 *
 * The format of a section:
 * `<div data-bm-condition='[{"connector":"and","category":"tags","mode":"any","values":["vip"]}]'>`.
 * The value is a JSON list of audience filters with the categories
 * attributes, tags, lists and topics, or a segment condition
 * `{"segment_id": n}`. The caps for one body are 10 distinct conditions, a
 * depth of 3, 10 filters for each condition, 100 values for each filter,
 * 4096 bytes for each value and 200 references.
 *
 * The stored value comes from the record, never from the request. A value
 * whose sections equal the stored sections saves (R1). A section that the
 * stored value also has skips the reference checks, so a tag deleted after
 * the save does not block an unrelated edit.
 *
 * @phpstan-import-type ParseResult from ContentConditions
 * @phpstan-import-type Section from ContentConditions
 */
class ValidContentConditions implements ValidationRule
{
    public const BLOCK = 'A block cannot have a conditional section.';

    public const TEMPLATE = 'An email template cannot have a conditional section.';

    /** The most values in one filter. */
    private const MAX_VALUES = 100;

    /** The most tag, list, topic and segment references in one body. Both caps bound the lookup queries. */
    private const MAX_REFERENCES = 200;

    public function __construct(
        private readonly ?string $stored = null,
        private readonly ?string $refusal = null,
    ) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || stripos($value, ContentConditions::ATTRIBUTE) === false) {
            return;
        }

        $result = ContentConditions::parse($value);
        $stored = ContentConditions::parse($this->stored ?? '');

        if ($this->stored !== null && self::signature($result) === self::signature($stored)) {
            return;
        }

        $error = $this->refusal
            ?? self::structureError($value, $result)
            ?? self::referenceError($result['sections'], array_filter(array_column($stored['sections'], 'key')));

        if ($error !== null) {
            $fail($error);
        }
    }

    /**
     * The first error of the HTML, or of a section in order, or null.
     *
     * @param  ParseResult  $result
     */
    private static function structureError(string $html, array $result): ?string
    {
        if (! $result['balanced']) {
            return preg_match('/<(svg|math)\b/i', $html) === 1 || ContentConditions::balancedWithoutAttribute($html)
                ? 'Remove the text "data-bm-condition" and any svg or math element from the email body.'
                : 'The :attribute has a <div> without its closing </div>.';
        }

        if ($result['stray'] > 0) {
            return 'Section '.self::strayNumber($html, $result['sections']).': a condition must be on a div.';
        }

        $keys = [];

        foreach ($result['sections'] as $section) {
            if ($section['error'] !== null) {
                return $section['error'];
            }

            $keys[(string) $section['key']] = true;
            $error = match (true) {
                count($keys) > ContentConditions::MAX_CONDITIONS => 'an email can have at most '.ContentConditions::MAX_CONDITIONS.' different conditions.',
                $section['depth'] > ContentConditions::MAX_DEPTH => 'sections can nest at most '.ContentConditions::MAX_DEPTH.' levels deep.',
                default => self::filterError((array) $section['condition']),
            };

            if ($error !== null) {
                return "Section {$section['number']}: ".lcfirst($error);
            }
        }

        $over = ConditionReferences::collect($result['sections'])[self::MAX_REFERENCES] ?? null;

        return $over === null ? null : "Section {$over[0]}: the conditions of an email can refer to at most ".self::MAX_REFERENCES.' tags, lists, topics and segments.';
    }

    /**
     * The number of the first stray attribute: one more than the sections
     * that open before it. The HTML is balanced, so each occurrence of the
     * attribute name is an attribute that parse() read.
     *
     * @param  list<Section>  $sections
     */
    private static function strayNumber(string $html, array $sections): int
    {
        $offset = -1;

        while (($offset = stripos($html, ContentConditions::ATTRIBUTE, $offset + 1)) !== false) {
            $before = array_filter($sections, fn (array $section): bool => $section['open_start'] < $offset);

            if (array_filter($before, fn (array $section): bool => $offset < $section['open_end']) === []) {
                return count($before) + 1;
            }
        }

        return count($sections) + 1;
    }

    /**
     * The first AudienceFilters error of the filters of a condition.
     *
     * @param  array<array-key, mixed>  $condition
     */
    private static function filterError(array $condition): ?string
    {
        if (array_key_exists('segment_id', $condition)) {
            return null;
        }

        foreach ($condition as $filter) {
            $label = ConditionReferences::label($filter['category']);
            $error = self::filterShapeError($filter, $label);

            if ($error !== null) {
                return $error;
            }

            foreach ((array) $filter['values'] as $value) {
                $error = self::valueError($label, $value);

                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    /**
     * The mode and the size of the values list of one filter.
     *
     * @param  array<array-key, mixed>  $filter
     */
    private static function filterShapeError(array $filter, ?string $label): ?string
    {
        $values = $filter['values'] ?? null;

        if (FilterMode::tryFrom(is_string($filter['mode'] ?? null) ? $filter['mode'] : '') === null) {
            return 'A match mode is required for this filter.';
        }

        if (! is_array($values) || $values === []) {
            return $label === null ? 'Choose an attribute for this filter.' : "Choose at least one {$label}.";
        }

        if (count($values) > self::MAX_VALUES) {
            return 'A filter can have at most '.self::MAX_VALUES.' values.';
        }

        return null;
    }

    /**
     * One value of a filter: an attribute value, a tag name, or an id.
     */
    private static function valueError(?string $label, mixed $value): ?string
    {
        return match ($label) {
            null => AudienceFilters::attributeValueError($value),
            'tag' => is_string($value) && trim($value) !== '' ? null : 'Choose at least one tag.',
            default => is_numeric($value) && (int) $value > 0 ? null : "Choose at least one {$label}.",
        };
    }

    /**
     * The first tag, list, topic or segment that does not exist in the
     * client, in section order. A section with a stored key is skipped.
     *
     * @param  list<Section>  $sections
     * @param  array<array-key, string|null>  $storedKeys
     */
    private static function referenceError(array $sections, array $storedKeys): ?string
    {
        $changed = array_values(array_filter($sections, fn (array $section): bool => ! in_array($section['key'], $storedKeys, true)));
        $missing = ConditionReferences::missing(Tenant::id() ?? 0, ConditionReferences::collect($changed));

        if ($missing === []) {
            return null;
        }

        [$number, $label, $value] = $missing[0];

        return $label === 'tag'
            ? "Section {$number}: the tag \"{$value}\" does not exist."
            : "Section {$number}: the {$label} {$value} does not exist.";
    }

    /**
     * What the rule judges in a parse result: the structure and, per
     * section, its depth and its condition key (or its decoded raw value
     * when it has an error).
     *
     * @param  ParseResult  $result
     * @return array{bool, int, list<string>}
     */
    private static function signature(array $result): array
    {
        return [$result['balanced'], $result['stray'], array_map(
            fn (array $section): string => $section['depth'].':'.($section['key'] ?? html_entity_decode((string) $section['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            $result['sections'],
        )];
    }
}
