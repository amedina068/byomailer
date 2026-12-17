<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/**
 * The PHP port of inlineElementDefaults() in
 * resources/js/components/tiptap/elementDefaults.ts.
 *
 * The dashboard editor adds these inline styles before it saves HTML. The
 * values are in elementDefaults.json, which both sides read. If you change
 * the algorithm here, make the same change in the TypeScript function. Both
 * sides run the cases in elementDefaultsParity.json, so a drift fails a test.
 */
class EmailElementDefaults
{
    public const DEFINITION_PATH = 'js/components/tiptap/elementDefaults.json';

    /**
     * @var array{properties: array<string, string>, elements: array<string, array<string, string>>}|null
     */
    private static ?array $definition = null;

    /**
     * @return array{properties: array<string, string>, elements: array<string, array<string, string>>}
     */
    public static function definition(): array
    {
        return self::$definition ??= json_decode(
            (string) file_get_contents(resource_path(self::DEFINITION_PATH)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Add each default style property that an element does not already set.
     * A property in the `style` attribute always wins over the default.
     */
    public static function inline(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        return TemplatePlaceholders::shield($html, function (string $shielded) use ($html): string {
            $document = self::load($shielded);
            $body = $document?->getElementsByTagName('body')->item(0);

            if ($body === null) {
                return $html;
            }

            self::applyDefaults($document);

            $result = '';

            foreach ($body->childNodes as $child) {
                $result .= $document->saveHTML($child);
            }

            return $result;
        });
    }

    private static function load(string $html): ?DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        $loaded = $document->loadHTML(
            '<html><head><meta charset="UTF-8"/></head><body>'.$html.'</body></html>',
            LIBXML_HTML_NODEFDTD,
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    private static function applyDefaults(DOMDocument $document): void
    {
        $definition = self::definition();

        foreach ($definition['elements'] as $tag => $defaults) {
            foreach ($document->getElementsByTagName($tag) as $element) {
                self::applyToElement($element, $defaults, $definition['properties']);
            }
        }
    }

    /**
     * @param  array<string, string>  $defaults
     * @param  array<string, string>  $properties
     */
    private static function applyToElement(DOMElement $element, array $defaults, array $properties): void
    {
        $existing = $element->getAttribute('style');
        $additions = [];

        foreach ($properties as $key => $property) {
            $value = $defaults[$key] ?? null;

            if ($value === null || $value === '' || self::hasStyleProperty($existing, $property)) {
                continue;
            }

            $additions[] = "{$property}: {$value}";
        }

        if ($additions === []) {
            return;
        }

        $trimmed = (string) preg_replace('/;$/', '', trim($existing));
        $addition = implode('; ', $additions);

        $element->setAttribute('style', $trimmed === '' ? $addition : "{$trimmed}; {$addition}");
    }

    private static function hasStyleProperty(string $style, string $property): bool
    {
        return preg_match('/(?:^|;)\s*'.preg_quote($property, '/').'\s*:/i', $style) === 1;
    }
}
