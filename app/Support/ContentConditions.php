<?php

namespace App\Support;

use JsonException;

/**
 * Reads the conditional sections of an email body. A section is a
 * <div data-bm-condition="..."> element.
 *
 * The parser works on the string, not on a DOM, because DOMDocument writes
 * the whole body again and encodes {{ }} in href values. It reads tags the
 * way a browser does: both quote kinds, comments as one token, and the text
 * of raw-text elements up to their close tag. A section that the parser
 * cannot read gets an error, and the callers hide it. The parser never
 * marks a doubtful section as valid.
 *
 * A condition is a JSON list of audience filters with the categories
 * attributes, tags, lists and topics, or a {"segment_id": n} object. Its key
 * is "c_" plus the first 16 hex characters of the sha256 of the canonical
 * JSON (object keys sorted, no spaces).
 *
 * Offsets are byte offsets. "open_end" and "close_end" point after the ">".
 * "close_start" and "close_end" are null when the section has no close tag.
 * "depth" is 1 for a section that no other section contains.
 *
 * @phpstan-type Section array{
 *     number: int,
 *     open_start: int,
 *     open_end: int,
 *     close_start: int|null,
 *     close_end: int|null,
 *     depth: int,
 *     raw: string|null,
 *     condition: array<array-key, mixed>|null,
 *     key: string|null,
 *     error: string|null,
 * }
 * @phpstan-type ParseResult array{
 *     sections: list<Section>,
 *     balanced: bool,
 *     stray: int,
 *     conditions: int,
 *     depth: int,
 * }
 */
class ContentConditions
{
    public const ATTRIBUTE = 'data-bm-condition';

    /** The most distinct conditions in one email. The callers enforce it with "conditions". */
    public const MAX_CONDITIONS = 10;

    /** The deepest nesting of sections. The callers enforce it with "depth". */
    public const MAX_DEPTH = 3;

    public const MAX_FILTERS = 10;

    /** The size cap of an email body (500KB). parse() reports longer HTML as unbalanced. */
    public const MAX_HTML_BYTES = 524288;

    public const MAX_VALUE_BYTES = 4096;

    public const CATEGORIES = ['attributes', 'tags', 'lists', 'topics'];

    private const LIQUID_ERROR = 'a condition cannot contain {{ or {%.';

    /** HTML whitespace. PCRE \s also matches a vertical tab, which HTML does not. */
    private const WHITESPACE = " \t\n\f\r";

    /** Elements whose content is text up to their own close tag. */
    private const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * Read every section of the HTML. "balanced" is false when a </div> has
     * no open <div>, when a <div> has no </div>, when the HTML ends inside
     * a tag, when the HTML has an svg or math element, or when the HTML is
     * longer than MAX_HTML_BYTES. It is also false when the words
     * data-bm-condition occur more often than the attributes the parser read,
     * for example in text or in a comment. This backstop closes any gap
     * between the parser and a browser. "stray" counts the data-bm-condition attributes on tags that are
     * not a <div> start tag. "conditions" counts the distinct keys of the
     * valid sections, and "depth" is the deepest section depth.
     *
     * @return ParseResult
     */
    public static function parse(string $html): array
    {
        if (strlen($html) > self::MAX_HTML_BYTES) {
            return ['sections' => [], 'balanced' => false, 'stray' => 0, 'conditions' => 0, 'depth' => 0];
        }

        $sections = [];
        $openDivs = [];
        $openSections = 0;
        $balanced = true;
        $stray = 0;
        $attributesRead = 0;
        $position = 0;

        while (($start = strpos($html, '<', $position)) !== false) {
            $position = self::nonTagEnd($html, $start) ?? $start;

            if ($position !== $start) {
                continue;
            }

            $closing = $html[$start + 1] === '/';
            $tag = self::readTag($html, $start + ($closing ? 2 : 1));

            if ($tag === null) {
                $balanced = false;

                break;
            }

            [$name, $attributes, $position] = $tag;

            if (! $closing && ($name === 'svg' || $name === 'math')) {
                // In svg and math, a browser reads title and style as markup, not as raw text.
                $balanced = false;

                break;
            }

            $conditionAttributes = array_values(array_filter($attributes, fn (array $attribute): bool => $attribute[0] === self::ATTRIBUTE));

            $attributesRead += count($conditionAttributes);

            if ($closing || $name !== 'div') {
                $stray += count($conditionAttributes);
            }

            if ($closing && $name === 'div' && $openDivs === []) {
                $balanced = false;
            } elseif ($closing && $name === 'div') {
                // Each open div holds its section index, or null for a plain div.
                $index = array_pop($openDivs);

                if ($index !== null) {
                    $openSections--;
                    $sections[$index]['close_start'] = $start;
                    $sections[$index]['close_end'] = $position;
                }
            } elseif (! $closing && in_array($name, self::RAW_TEXT_ELEMENTS, true)) {
                $found = preg_match('/<\/'.$name.'['.self::WHITESPACE.'\/>]/i', $html, $match, PREG_OFFSET_CAPTURE, $position);
                $position = $found === 1 ? $match[0][1] : strlen($html);
            } elseif (! $closing && $name === 'div' && $conditionAttributes === []) {
                $openDivs[] = null;
            } elseif (! $closing && $name === 'div') {
                $sections[] = self::section(count($sections) + 1, $start, $position, ++$openSections, $conditionAttributes);
                $openDivs[] = count($sections) - 1;
            }
        }

        return [
            'sections' => $sections,
            'balanced' => $balanced && $openDivs === [] && substr_count(strtolower($html), self::ATTRIBUTE) <= $attributesRead,
            'stray' => $stray,
            'conditions' => count(array_unique(array_filter(array_column($sections, 'key')))),
            'depth' => $sections === [] ? 0 : max(array_column($sections, 'depth')),
        ];
    }

    /**
     * @param  list<array{string, string, bool}>  $attributes
     * @return Section
     */
    private static function section(int $number, int $start, int $end, int $depth, array $attributes): array
    {
        return [
            'number' => $number,
            'open_start' => $start,
            'open_end' => $end,
            'close_start' => null,
            'close_end' => null,
            'depth' => $depth,
            'raw' => $attributes[0][1],
            ...self::readCondition($number, $attributes),
        ];
    }

    /**
     * The offset after the markup at $start when it is not a start or end
     * tag, or null when it is a tag. A comment is one token. "<!", "<?" and
     * "</" with no name start a bogus comment up to the next ">". Another
     * "<" is text.
     */
    private static function nonTagEnd(string $html, int $start): ?int
    {
        if (substr_compare($html, '<!--', $start, 4) === 0) {
            return self::commentEnd($html, $start + 4);
        }

        $next = $html[$start + 1] ?? '';
        $closing = $next === '/';

        if (ctype_alpha($html[$start + ($closing ? 2 : 1)] ?? '')) {
            return null;
        }

        if ($next !== '!' && $next !== '?' && ! $closing) {
            return $start + 1;
        }

        $end = strpos($html, '>', $start);

        return $end === false ? strlen($html) : $end + 1;
    }

    /**
     * Read and check the value of the data-bm-condition attribute of one
     * section. The Liquid check runs on the decoded value and again on the
     * canonical JSON, which catches an escaped "{".
     *
     * @param  list<array{string, string, bool}>  $attributes
     * @return array{condition: array<array-key, mixed>|null, key: string|null, error: string|null}
     */
    private static function readCondition(int $number, array $attributes): array
    {
        $fail = fn (string $message): array => ['condition' => null, 'key' => null, 'error' => "Section {$number}: {$message}"];

        if (count($attributes) > 1) {
            return $fail('a section can have only one data-bm-condition attribute.');
        }

        [, $raw, $quoted] = $attributes[0];

        if (! $quoted) {
            return $fail('put the data-bm-condition value in quotes.');
        }

        $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (self::hasLiquid($value)) {
            return $fail(self::LIQUID_ERROR);
        }

        try {
            $condition = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $fail('the condition is not valid JSON.');
        }

        $error = self::shapeError($condition, ltrim($value)[0] ?? '');

        if ($error !== null) {
            return $fail($error);
        }

        $canonical = json_encode(self::canonical($condition), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (self::hasLiquid($canonical)) {
            return $fail(self::LIQUID_ERROR);
        }

        return ['condition' => $condition, 'key' => 'c_'.substr(hash('sha256', $canonical), 0, 16), 'error' => null];
    }

    /**
     * The shape error of a decoded condition, or null. $first is the first
     * character of the JSON. It tells a {} object from a [] list, because
     * json_decode gives a PHP array for both.
     */
    private static function shapeError(mixed $condition, string $first): ?string
    {
        if (! is_array($condition) || $condition === []) {
            return 'the condition has no filters.';
        }

        if ($first === '{') {
            if (array_keys($condition) !== ['segment_id']) {
                return 'use {"segment_id": n} for a segment.';
            }

            return is_int($condition['segment_id']) && $condition['segment_id'] > 0 ? null : 'segment_id must be a positive whole number.';
        }

        if (count($condition) > self::MAX_FILTERS) {
            return 'a condition can have at most '.self::MAX_FILTERS.' filters.';
        }

        foreach ($condition as $filter) {
            $category = is_array($filter) ? ($filter['category'] ?? '') : '';

            if ($category === 'segment') {
                return 'use {"segment_id": n} for a segment.';
            }

            if (! in_array($category, self::CATEGORIES, true)) {
                return 'the category "'.(is_string($category) ? $category : '').'" cannot be used in a condition.';
            }

            if (self::hasLongString($filter)) {
                return 'a filter value can have at most '.self::MAX_VALUE_BYTES.' bytes.';
            }
        }

        return null;
    }

    private static function hasLongString(mixed $value): bool
    {
        if (is_string($value)) {
            return strlen($value) > self::MAX_VALUE_BYTES;
        }

        return is_array($value) && array_filter($value, self::hasLongString(...)) !== [];
    }

    private static function hasLiquid(string $value): bool
    {
        return str_contains($value, '{{') || str_contains($value, '{%');
    }

    /**
     * Sort the keys of every JSON object. The order of a list stays.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    /**
     * Read one tag from its name to its ">". Returns the lower-case name, the
     * attributes as [lower-case name, raw value, quoted] and the offset after
     * the ">". A missing value counts as an empty quoted value, as in a
     * browser. Returns null when the HTML ends inside the tag.
     *
     * @return array{string, list<array{string, string, bool}>, int}|null
     */
    private static function readTag(string $html, int $offset): ?array
    {
        $length = strlen($html);
        $nameLength = strcspn($html, self::WHITESPACE.'/>', $offset);
        $name = strtolower(substr($html, $offset, $nameLength));
        $offset += $nameLength;
        $attributes = [];

        while (true) {
            $offset += strspn($html, self::WHITESPACE.'/', $offset);

            if ($offset >= $length) {
                return null;
            }

            if ($html[$offset] === '>') {
                return [$name, $attributes, $offset + 1];
            }

            $first = $html[$offset] === '=' ? 1 : 0;
            $attributeLength = $first + strcspn($html, self::WHITESPACE.'/>=', $offset + $first);
            $attributeName = strtolower(substr($html, $offset, $attributeLength));
            $offset += $attributeLength;
            $offset += strspn($html, self::WHITESPACE, $offset);

            if (($html[$offset] ?? '') !== '=') {
                $attributes[] = [$attributeName, '', true];

                continue;
            }

            $offset += 1 + strspn($html, self::WHITESPACE, $offset + 1);
            $quote = $html[$offset] ?? '';

            if ($quote === '"' || $quote === "'") {
                $close = strpos($html, $quote, $offset + 1);

                if ($close === false) {
                    return null;
                }

                $attributes[] = [$attributeName, substr($html, $offset + 1, $close - $offset - 1), true];
                $offset = $close + 1;

                continue;
            }

            $valueLength = strcspn($html, self::WHITESPACE.'>', $offset);
            $attributes[] = [$attributeName, substr($html, $offset, $valueLength), false];
            $offset += $valueLength;
        }
    }

    /**
     * The offset after the comment whose text starts at $offset. "<!-->" and
     * "<!--->" end at once, and "--!>" also ends a comment, as in a browser.
     * A comment with no end runs to the end of the HTML.
     */
    private static function commentEnd(string $html, int $offset): int
    {
        if (($html[$offset] ?? '') === '>') {
            return $offset + 1;
        }

        if (substr_compare($html, '->', $offset, 2) === 0) {
            return $offset + 2;
        }

        $found = preg_match('/--!?>/', $html, $match, PREG_OFFSET_CAPTURE, $offset);

        return $found === 1 ? $match[0][1] + strlen($match[0][0]) : strlen($html);
    }
}
