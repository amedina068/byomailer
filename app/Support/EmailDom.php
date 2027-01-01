<?php

namespace App\Support;

use Closure;
use DOMDocument;
use DOMElement;

/**
 * One way to change email HTML through DOMDocument.
 */
class EmailDom
{
    /**
     * Load an HTML fragment, run the callback on its body, and return the new
     * HTML. Each `{{ variable }}` placeholder stays as it is. If the parser
     * cannot read the HTML, the result is the original HTML. For `$liquid`, see
     * TemplatePlaceholders::shield().
     *
     * @param  Closure(DOMElement, DOMDocument): void  $change
     */
    public static function transform(string $html, Closure $change, bool $liquid = true): string
    {
        if (trim($html) === '') {
            return $html;
        }

        return TemplatePlaceholders::shield($html, function (string $shielded) use ($html, $change): string {
            $document = self::load($shielded);
            $body = $document?->getElementsByTagName('body')->item(0);

            if ($document === null || $body === null) {
                return $html;
            }

            $change($body, $document);

            $result = '';

            foreach ($body->childNodes as $child) {
                $result .= $document->saveHTML($child);
            }

            return $result;
        }, $liquid);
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
}
