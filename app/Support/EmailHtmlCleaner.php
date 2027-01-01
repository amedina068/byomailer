<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Makes the HTML of a sent email short and valid. The stored content does not
 * change: the editor needs its slot marker and its inline styles.
 *
 * The email document in `emails.newsletter` sets the base text style. A style
 * that repeats an inherited value adds no information, so the cleaner removes
 * it. A style that changes a value always stays.
 */
class EmailHtmlCleaner
{
    /**
     * The text style of the content container in `emails.newsletter`. If you
     * change one, change the other. EmailHtmlShellTest compares the two.
     */
    public const BASE_STYLE = [
        'font-family' => 'Arial, Helvetica, sans-serif',
        'font-size' => '16px',
        'line-height' => '1.5',
        'color' => '#1f2937',
    ];

    /**
     * Properties that the browser sets on an element by itself. The inherited
     * value does not reach these elements, so an equal value must stay.
     */
    private const BROWSER_STYLES = [
        'a' => ['color'],
        'b' => ['font-weight'],
        'strong' => ['font-weight'],
        'h1' => ['font-size', 'font-weight'],
        'h2' => ['font-size', 'font-weight'],
        'h3' => ['font-size', 'font-weight'],
        'h4' => ['font-size', 'font-weight'],
        'h5' => ['font-size', 'font-weight'],
        'h6' => ['font-size', 'font-weight'],
        'big' => ['font-size'],
        'small' => ['font-size'],
        'sub' => ['font-size'],
        'sup' => ['font-size'],
        'code' => ['font-family', 'font-size'],
        'kbd' => ['font-family', 'font-size'],
        'pre' => ['font-family', 'font-size'],
        'samp' => ['font-family', 'font-size'],
        'tt' => ['font-family', 'font-size'],
        'font' => ['font-family', 'font-size', 'color'],
        'mark' => ['color'],
        'hr' => ['color'],
        'th' => ['font-weight'],
    ];

    /**
     * Outlook does not pass the text style into a table, and a form control
     * has its own font. The content of these elements keeps its first style.
     */
    private const STYLE_BOUNDARIES = ['table', 'button', 'input', 'select', 'textarea'];

    private const BLOCK_ELEMENTS = [
        'address', 'article', 'blockquote', 'center', 'div', 'dl', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'header', 'hr', 'main', 'ol', 'p', 'pre', 'section', 'table', 'ul',
    ];

    /**
     * Elements with no left or right margin by default.
     */
    private const VERTICAL_MARGIN_ELEMENTS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'ol', 'p', 'ul'];

    public static function clean(string $html, bool $liquid = true): string
    {
        if (! str_contains($html, '<')) {
            return $html;
        }

        return EmailDom::transform($html, function (DOMElement $body, DOMDocument $document): void {
            self::flattenContentSlots($document);

            // The rules of a stylesheet can need an inline style that looks repeated.
            if ($document->getElementsByTagName('style')->length > 0) {
                return;
            }

            self::cleanChildren($body, [...self::BASE_STYLE, 'font-weight' => '400'], false);
        }, $liquid);
    }

    /**
     * Remove each slot marker and keep its content. A template often has
     * `<p>{{ content }}</p>`. A paragraph cannot contain blocks, so the parser
     * closes it before the slot and leaves an empty paragraph there.
     */
    private static function flattenContentSlots(DOMDocument $document): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('div')) as $slot) {
            if ($slot->getAttribute('data-slot') !== 'content') {
                continue;
            }

            $paragraph = $slot->previousSibling;

            if ($paragraph instanceof DOMElement && $paragraph->tagName === 'p' && self::isEmpty($paragraph)) {
                if (! self::hasBlockChild($slot)) {
                    self::moveChildren($slot, $paragraph, null);
                } else {
                    $paragraph->remove();
                }
            }

            self::unwrap($slot);
        }
    }

    private static function hasBlockChild(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->tagName, self::BLOCK_ELEMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isEmpty(DOMElement $element): bool
    {
        return $element->getElementsByTagName('*')->length === 0
            && preg_match('/^[ \t\r\n]*$/', $element->textContent) === 1;
    }

    /**
     * @param  array<string, string|null>  $inherited  A null value is not known, so it never matches.
     */
    private static function cleanChildren(DOMElement $parent, array $inherited, bool $underlinedLink): void
    {
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                self::cleanElement($child, $inherited, $underlinedLink);
            }
        }
    }

    /**
     * @param  array<string, string|null>  $inherited
     */
    private static function cleanElement(DOMElement $element, array $inherited, bool $underlinedLink): void
    {
        $tag = strtolower($element->tagName);

        if (in_array($tag, self::STYLE_BOUNDARIES, true)) {
            $inherited = array_fill_keys(array_keys($inherited), null);
        }

        foreach (self::BROWSER_STYLES[$tag] ?? [] as $property) {
            $inherited[$property] = null;
        }

        $declarations = self::parseStyle($element->getAttribute('style'));

        if ($declarations === null) {
            // The style is not simple to read. Keep it and trust no inherited value.
            $inherited = array_fill_keys(array_keys($inherited), null);
        } elseif ($declarations !== []) {
            [$kept, $inherited] = self::withoutRepeatedStyles($declarations, $inherited);
            $kept = self::withShortMargin($tag, $kept);

            if ($kept === []) {
                $element->removeAttribute('style');
            } elseif ($kept !== $declarations) {
                $element->setAttribute('style', self::formatStyle($kept));
            }
        }

        if ($tag === 'a') {
            $underlinedLink = str_starts_with(strtolower($declarations['text-decoration'] ?? ''), 'underline');
        }

        self::cleanChildren($element, $inherited, $underlinedLink);

        $repeatsUnderline = $tag === 'u' && $underlinedLink;

        if ($element->attributes->length === 0 && ($tag === 'span' || $repeatsUnderline)) {
            self::unwrap($element);
        }
    }

    /**
     * @param  array<string, string>  $declarations
     * @param  array<string, string|null>  $inherited
     * @return array{array<string, string>, array<string, string|null>}
     */
    private static function withoutRepeatedStyles(array $declarations, array $inherited): array
    {
        // The `font` shorthand sets most text properties together.
        if (isset($declarations['font'])) {
            return [$declarations, array_fill_keys(array_keys($inherited), null)];
        }

        foreach (array_keys($inherited) as $property) {
            $value = $declarations[$property] ?? null;

            if ($value === null) {
                continue;
            }

            if (! self::isAbsolute($property, $value)) {
                $inherited[$property] = null;

                continue;
            }

            if ($inherited[$property] !== null && self::normalize($inherited[$property]) === self::normalize($value)) {
                unset($declarations[$property]);

                continue;
            }

            $inherited[$property] = $value;
        }

        return [$declarations, $inherited];
    }

    /**
     * Is the value the same on each element? `1.2em` or `bolder` is not.
     */
    private static function isAbsolute(string $property, string $value): bool
    {
        if (preg_match('/!important|\b(?:inherit|initial|unset|revert|currentcolor|var|calc)\b|byoph/i', $value) === 1) {
            return false;
        }

        return match ($property) {
            'font-size' => preg_match('/^[\d.]+(?:px|pt)$/i', $value) === 1,
            'font-weight' => preg_match('/^(?:\d+|normal|bold)$/i', $value) === 1,
            'line-height' => preg_match('/^[\d.]+(?:px|pt)?$/i', $value) === 1,
            default => true,
        };
    }

    private static function normalize(string $value): string
    {
        $value = strtolower((string) preg_replace('/\s*,\s*/', ',', str_replace(['"', "'"], '', trim($value))));

        if (preg_match('/^rgb\((\d{1,3}),(\d{1,3}),(\d{1,3})\)$/', $value, $rgb) === 1) {
            return sprintf('#%02x%02x%02x', (int) $rgb[1], (int) $rgb[2], (int) $rgb[3]);
        }

        return match ($value) {
            'normal' => '400',
            'bold' => '700',
            default => $value,
        };
    }

    /**
     * `margin-top: 0; margin-bottom: 16px` becomes `margin: 0 0 16px`.
     *
     * @param  array<string, string>  $declarations
     * @return array<string, string>
     */
    private static function withShortMargin(string $tag, array $declarations): array
    {
        $margins = array_filter(
            array_keys($declarations),
            fn (string $property): bool => str_starts_with($property, 'margin'),
        );
        sort($margins);

        if (! in_array($tag, self::VERTICAL_MARGIN_ELEMENTS, true) || $margins !== ['margin-bottom', 'margin-top']) {
            return $declarations;
        }

        ['margin-top' => $top, 'margin-bottom' => $bottom] = $declarations;

        if (preg_match('/^[\d.]+[a-z]*$/i', $top) !== 1 || preg_match('/^[\d.]+[a-z]*$/i', $bottom) !== 1) {
            return $declarations;
        }

        unset($declarations['margin-top'], $declarations['margin-bottom']);

        return [...$declarations, 'margin' => $top === $bottom ? "{$top} 0" : "{$top} 0 {$bottom}"];
    }

    /**
     * Read a style attribute. The result is null when a property repeats or a
     * part is not a declaration, because the order then has a meaning.
     *
     * @return array<string, string>|null
     */
    private static function parseStyle(string $style): ?array
    {
        $pattern = '/(?:[^;"\'()]|"[^"]*"|\'[^\']*\'|\([^)]*\))+/';
        preg_match_all($pattern, $style, $matches);

        // The remaining text has only separators, or the style has an open quote or parenthesis.
        if (trim((string) preg_replace($pattern, '', $style), '; ') !== '') {
            return null;
        }

        $declarations = [];

        foreach ($matches[0] as $part) {
            if (trim($part) === '') {
                continue;
            }

            [$property, $value] = array_map(trim(...), explode(':', $part, 2)) + [1 => ''];
            $property = strtolower($property);

            if (preg_match('/^-?[a-z][a-z-]*$/', $property) !== 1 || $value === '' || isset($declarations[$property])) {
                return null;
            }

            $declarations[$property] = $value;
        }

        return $declarations;
    }

    /**
     * @param  array<string, string>  $declarations
     */
    private static function formatStyle(array $declarations): string
    {
        return implode('; ', array_map(
            fn (string $property, string $value): string => "{$property}: {$value}",
            array_keys($declarations),
            $declarations,
        ));
    }

    private static function unwrap(DOMElement $element): void
    {
        if ($element->parentNode !== null) {
            self::moveChildren($element, $element->parentNode, $element);
        }

        $element->remove();
    }

    private static function moveChildren(DOMElement $from, DOMNode $to, ?DOMNode $before): void
    {
        while ($from->firstChild !== null) {
            $to->insertBefore($from->firstChild, $before);
        }
    }
}
