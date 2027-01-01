<?php

namespace App\Support;

use App\Support\ContentConditions\ConditionValue;
use App\Support\ContentConditions\HtmlTagScanner;
use App\Support\Liquid\LiquidException;
use RuntimeException;

/**
 * Reads the conditional sections of an email body. A section is a
 * <div data-bm-condition="..."> element. HtmlTagScanner reads the tags at
 * string level, and ConditionValue reads and checks each value.
 *
 * A section that the parser cannot read gets an error, and the callers hide
 * it. The parser never marks a doubtful section as valid.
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

    /** The size cap of an email body (500KB). parse() reports longer HTML as unbalanced. */
    public const MAX_HTML_BYTES = 524288;

    /**
     * Read every section of the HTML. "balanced" is false when a </div> has
     * no open <div>, when a <div> has no </div>, when the HTML ends inside
     * a tag, when the HTML has an svg or math element, or when the HTML is
     * longer than MAX_HTML_BYTES. It is also false when the words
     * data-bm-condition occur more often than the attributes the parser read,
     * for example in text or in a comment. This backstop closes any gap
     * between the parser and a browser.
     *
     * "stray" counts the data-bm-condition attributes on tags that are not a
     * <div> start tag. "conditions" counts the distinct keys of the valid
     * sections, and "depth" is the deepest section depth.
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
            $position = HtmlTagScanner::nonTagEnd($html, $start) ?? $start;

            if ($position !== $start) {
                continue;
            }

            $closing = $html[$start + 1] === '/';
            $tag = HtmlTagScanner::readTag($html, $start + ($closing ? 2 : 1));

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
            } elseif (! $closing && ($rawTextEnd = HtmlTagScanner::rawTextEnd($html, $name, $position)) !== null) {
                $position = $rawTextEnd;
            } elseif (! $closing && $name === 'div' && $conditionAttributes === []) {
                $openDivs[] = null;
            } elseif (! $closing && $name === 'div') {
                $sections[] = self::section(count($sections) + 1, $start, $position, ++$openSections, $conditionAttributes);
                $openDivs[] = count($sections) - 1;
            }
        }

        return [
            'sections' => $sections,
            'balanced' => $balanced && $openDivs === [] && substr_count(mb_strtolower($html), self::ATTRIBUTE) <= $attributesRead,
            'stray' => $stray,
            'conditions' => count(array_unique(array_filter(array_column($sections, 'key')))),
            'depth' => $sections === [] ? 0 : max(array_column($sections, 'depth')),
        ];
    }

    /**
     * True when the HTML has the words data-bm-condition anywhere, in any
     * case. Only such HTML can have a section, so the send routes it away
     * from the SES bulk template.
     */
    public static function mentions(string $html): bool
    {
        return stripos($html, self::ATTRIBUTE) !== false;
    }

    /**
     * Compile each section into `{% if bm_condition.<key> %}…{% endif %}`.
     * The open tag and the close tag of the section go, and its content
     * stays. A section with an error goes with its content, so it is hidden.
     * HTML that does not mention the attribute stays byte-identical.
     *
     * A section must not overlap a Liquid tag: its content must be whole
     * Liquid, and its if tag must be a real tag, not raw or comment text. The
     * author must not type bm_condition, so no typed read can stand in for a
     * compiled one. After the compile, the attribute name must not occur
     * anywhere in the output. This check is stricter than a parse() of it.
     *
     * @throws LiquidException
     */
    public static function compile(string $html): string
    {
        if (! self::mentions($html)) {
            return $html;
        }

        $result = self::parse($html);

        if (preg_match('/'.Liquid::CONDITION_VARIABLE_PREFIX.'(?![\w-])/', $html) === 1) {
            throw self::failure(LiquidException::SECTION_NOT_READABLE);
        }

        if (! $result['balanced']) {
            throw self::failure(self::balancedWithoutAttribute($html) ? LiquidException::SECTION_NOT_READABLE : LiquidException::SECTION_NOT_CLOSED);
        }

        if ($result['stray'] > 0) {
            throw self::failure(LiquidException::SECTION_NOT_READABLE);
        }

        if ($result['conditions'] > self::MAX_CONDITIONS || $result['depth'] > self::MAX_DEPTH) {
            throw self::failure(LiquidException::TOO_MANY_SECTIONS);
        }

        $edits = [];
        $hiddenUntil = 0;

        foreach ($result['sections'] as $section) {
            if ($section['open_start'] < $hiddenUntil) {
                continue;
            }

            if ($section['key'] === null) {
                $hiddenUntil = (int) $section['close_end'];
                $edits[] = [$section['open_start'], $hiddenUntil, ''];

                continue;
            }

            $edits[] = [$section['open_start'], $section['open_end'], '{% if '.Liquid::CONDITION_VARIABLE_PREFIX.'.'.$section['key'].' %}'];
            $edits[] = [(int) $section['close_start'], (int) $section['close_end'], '{% endif %}'];
        }

        usort($edits, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        // Build the output and map each edit offset to its output offset.
        $output = '';
        $cursor = 0;
        $offsets = [];

        foreach ($edits as [$start, $end, $replacement]) {
            $output .= substr($html, $cursor, $start - $cursor);
            $offsets[$start] = strlen($output);
            $output .= $replacement;
            $offsets[$end] = strlen($output);
            $cursor = $end;
        }

        $output .= substr($html, $cursor);

        if (self::mentions($output)) {
            throw self::failure(LiquidException::SECTION_NOT_READABLE);
        }

        self::assertNoOverlap($output, array_map(
            fn (array $section): array => [$section['key'], $offsets[$section['open_end']], $offsets[$section['close_start']]],
            array_filter($result['sections'], fn (array $section): bool => isset($offsets[$section['open_end']]) && $section['key'] !== null),
        ));

        return $output;
    }

    /**
     * Throw when a compiled section overlaps a Liquid tag. Output that does
     * not parse as Liquid passes here, because each render of it throws.
     *
     * @param  array<int, array{string, int, int}>  $sections  the key and the output offsets of the content of each compiled section
     *
     * @throws LiquidException
     */
    private static function assertNoOverlap(string $output, array $sections): void
    {
        $reads = Liquid::conditionReads($output);

        if ($reads === null) {
            return;
        }

        $expected = array_count_values(array_map(fn (array $section): string => Liquid::CONDITION_VARIABLE_PREFIX.'.'.$section[0], $sections));
        ksort($expected);

        if ($reads !== $expected) {
            throw self::failure(LiquidException::SECTION_OVERLAPS_LIQUID);
        }

        foreach ($sections as [, $start, $end]) {
            if (Liquid::error(substr($output, $start, $end - $start)) !== null) {
                throw self::failure(LiquidException::SECTION_OVERLAPS_LIQUID);
            }
        }
    }

    private static function failure(string $message): LiquidException
    {
        return new LiquidException(null, new RuntimeException("Conditional section compile: {$message}"), $message);
    }

    /**
     * True when parse() finds the HTML balanced with the attribute name
     * replaced. parse() is also unbalanced for the backstop (the attribute
     * name in text or in a comment). Without the name, only the divs, the
     * tags and the size count. So for HTML that parse() finds unbalanced,
     * true means that the backstop caused it.
     */
    public static function balancedWithoutAttribute(string $html): bool
    {
        return self::parse(str_ireplace(self::ATTRIBUTE, 'data-bm-x', $html))['balanced'];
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
            ...ConditionValue::read($number, $attributes),
        ];
    }
}
