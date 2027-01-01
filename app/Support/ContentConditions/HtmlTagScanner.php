<?php

namespace App\Support\ContentConditions;

/**
 * Reads HTML tags at string level, the way a browser does: both quote kinds,
 * a ">" inside a quoted value, comments as one token, bogus comments, and the
 * text of raw-text elements up to their close tag. ContentConditions::parse()
 * uses it, because DOMDocument writes the whole body again and encodes {{ }}
 * in href values.
 */
class HtmlTagScanner
{
    /** HTML whitespace. PCRE \s also matches a vertical tab, which HTML does not. */
    private const WHITESPACE = " \t\n\f\r";

    /** Elements whose content is text up to their own close tag. */
    private const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * The offset after the markup at $start when it is not a start or end
     * tag, or null when it is a tag. A comment is one token. "<!", "<?" and
     * "</" with no name start a bogus comment up to the next ">". Another
     * "<" is text.
     */
    public static function nonTagEnd(string $html, int $start): ?int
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
     * Read one tag from its name to its ">". Returns the lower-case name, the
     * attributes as [lower-case name, raw value, quoted] and the offset after
     * the ">". A missing value counts as an empty quoted value, as in a
     * browser. Returns null when the HTML ends inside the tag.
     *
     * @return array{string, list<array{string, string, bool}>, int}|null
     */
    public static function readTag(string $html, int $offset): ?array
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
     * The offset of the close tag of the raw-text element $name that starts
     * before $offset, or the end of the HTML when it has no close tag.
     * Returns null when $name is not a raw-text element.
     */
    public static function rawTextEnd(string $html, string $name, int $offset): ?int
    {
        if (! in_array($name, self::RAW_TEXT_ELEMENTS, true)) {
            return null;
        }

        $found = preg_match('/<\/'.$name.'['.self::WHITESPACE.'\/>]/i', $html, $match, PREG_OFFSET_CAPTURE, $offset);

        return $found === 1 ? $match[0][1] : strlen($html);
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
