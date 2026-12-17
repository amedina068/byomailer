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
 *     error: string|null,
 * }
 * @phpstan-type ParseResult array{
 *     sections: list<Section>,
 *     balanced: bool,
 *     stray: int,
 * }
 */
class ContentConditions
{
    public const ATTRIBUTE = 'data-bm-condition';

    /** HTML whitespace. PCRE \s also matches a vertical tab, which HTML does not. */
    private const WHITESPACE = " \t\n\f\r";

    /** Elements whose content is text up to their own close tag. */
    private const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * Read every section of the HTML. "balanced" is false when a </div> has
     * no open <div>, when a <div> has no </div>, or when the HTML ends inside
     * a tag. "stray" counts the data-bm-condition attributes on tags that are
     * not a <div> start tag.
     *
     * @return ParseResult
     */
    public static function parse(string $html): array
    {
        $sections = [];
        $openDivs = [];
        $balanced = true;
        $stray = 0;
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
            $conditionAttributes = array_values(array_filter($attributes, fn (array $attribute): bool => $attribute[0] === self::ATTRIBUTE));

            if ($closing || $name !== 'div') {
                $stray += count($conditionAttributes);
            }

            if ($closing && $name === 'div') {
                // -1 marks a plain div. An empty stack gives null: a </div> with no open <div>.
                $index = array_pop($openDivs);
                $balanced = $balanced && $index !== null;

                if ($index !== null && $index >= 0) {
                    $sections[$index]['close_start'] = $start;
                    $sections[$index]['close_end'] = $position;
                }
            } elseif (! $closing && in_array($name, self::RAW_TEXT_ELEMENTS, true)) {
                $found = preg_match('/<\/'.$name.'[ \t\n\f\r\/>]/i', $html, $match, PREG_OFFSET_CAPTURE, $position);
                $position = $found === 1 ? $match[0][1] : strlen($html);
            } elseif (! $closing && $name === 'div' && $conditionAttributes === []) {
                $openDivs[] = -1;
            } elseif (! $closing && $name === 'div') {
                $depth = count(array_filter($openDivs, fn (int $index): bool => $index >= 0)) + 1;
                $sections[] = self::section(count($sections) + 1, $start, $position, $depth, $conditionAttributes);
                $openDivs[] = count($sections) - 1;
            }
        }

        return [
            'sections' => $sections,
            'balanced' => $balanced && $openDivs === [],
            'stray' => $stray,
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
     * Read the value of the data-bm-condition attribute of one section.
     *
     * @param  list<array{string, string, bool}>  $attributes
     * @return array{condition: array<array-key, mixed>|null, error: string|null}
     */
    private static function readCondition(int $number, array $attributes): array
    {
        $fail = fn (string $message): array => ['condition' => null, 'error' => "Section {$number}: {$message}"];

        if (count($attributes) > 1) {
            return $fail('a section can have only one data-bm-condition attribute.');
        }

        [, $raw, $quoted] = $attributes[0];

        if (! $quoted) {
            return $fail('put the data-bm-condition value in quotes.');
        }

        try {
            $condition = json_decode(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $fail('the condition is not valid JSON.');
        }

        if (! is_array($condition)) {
            return $fail('the condition has no filters.');
        }

        return ['condition' => $condition, 'error' => null];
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
