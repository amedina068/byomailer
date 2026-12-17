<?php

namespace App\Rules;

use App\Enums\FilterMode;
use App\Models\MailList;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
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

    /** The filter categories with references, and the label of each in a message. */
    private const LABELS = ['tags' => 'tag', 'lists' => 'list', 'topics' => 'topic'];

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
            // parse() is also unbalanced for the backstop and for svg or math. With the attribute name gone, only the divs count.
            $backstop = preg_match('/<(svg|math)\b/i', $html) === 1
                || ContentConditions::parse(str_ireplace(ContentConditions::ATTRIBUTE, 'data-bm-x', $html))['balanced'];

            return $backstop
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

        return null;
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
     * The first AudienceFilters error of the filters of a condition. A
     * segment condition has no filters.
     *
     * @param  array<array-key, mixed>  $condition
     */
    private static function filterError(array $condition): ?string
    {
        foreach (array_key_exists('segment_id', $condition) ? [] : $condition as $filter) {
            $label = self::LABELS[$filter['category']] ?? null;
            $values = $filter['values'] ?? null;

            if (FilterMode::tryFrom(is_string($filter['mode'] ?? null) ? $filter['mode'] : '') === null) {
                return 'A match mode is required for this filter.';
            }

            if (! is_array($values) || $values === []) {
                return $label === null ? 'Choose an attribute for this filter.' : "Choose at least one {$label}.";
            }

            foreach ($values as $value) {
                $error = match ($label) {
                    null => AudienceFilters::attributeValueError($value),
                    'tag' => is_string($value) && trim($value) !== '' ? null : 'Choose at least one tag.',
                    default => is_numeric($value) && (int) $value > 0 ? null : "Choose at least one {$label}.",
                };

                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    /**
     * The first tag, list, topic or segment that does not exist in the
     * client, in section order. A section with a stored key is skipped. One
     * query per kind, so at most 4 queries.
     *
     * @param  list<Section>  $sections
     * @param  array<array-key, string|null>  $storedKeys
     */
    private static function referenceError(array $sections, array $storedKeys): ?string
    {
        $references = [];

        foreach ($sections as $section) {
            $condition = (array) $section['condition'];

            if (in_array($section['key'], $storedKeys, true)) {
                continue;
            }

            if (array_key_exists('segment_id', $condition)) {
                $references[] = [$section['number'], 'segment', (string) $condition['segment_id']];

                continue;
            }

            foreach ($condition as $filter) {
                $label = self::LABELS[$filter['category']] ?? null;

                foreach ($label === null ? [] : $filter['values'] as $value) {
                    $references[] = [$section['number'], $label, $label === 'tag' ? trim($value) : (string) (int) $value];
                }
            }
        }

        $models = ['tag' => [Tag::class, 'name'], 'list' => [MailList::class, 'id'], 'topic' => [Topic::class, 'id'], 'segment' => [Segment::class, 'id']];
        $existing = [];

        foreach ($models as $label => [$model, $column]) {
            $wanted = array_values(array_unique(array_column(array_filter($references, fn (array $reference): bool => $reference[1] === $label), 2)));
            $existing[$label] = $wanted === [] ? [] : array_map('strval', $model::query()
                ->where('client_id', Tenant::id() ?? 0)
                ->whereIn($column, $wanted)
                ->pluck($column)
                ->all());
        }

        foreach ($references as [$number, $label, $value]) {
            if (! in_array($value, $existing[$label], true)) {
                return $label === 'tag'
                    ? "Section {$number}: the tag \"{$value}\" does not exist."
                    : "Section {$number}: the {$label} {$value} does not exist.";
            }
        }

        return null;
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
