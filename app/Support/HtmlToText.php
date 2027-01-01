<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use Soundasleep\Html2Text;

/**
 * Single conversion point from email HTML to the `text/plain` alternative part.
 *
 * Every send path must use this. `strip_tags` was used in some places and it
 * throws away link URLs and block structure, which produces an empty-looking
 * plain part — a spam signal and a broken experience for text-only clients.
 */
class HtmlToText
{
    /**
     * Convert email HTML to plain text.
     *
     * A link becomes `text (url)`, so the reader sees the destination.
     * `ignore_errors => true` stops one malformed tag from the editor from
     * failing a whole send.
     */
    public static function convert(?string $html, bool $liquid = true): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        if (str_contains($html, '<')) {
            $html = EmailDom::transform($html, function (DOMElement $body, DOMDocument $document): void {
                self::rewriteLinks($document);
                self::flattenListItems($document);
                self::shortenRules($document);
            }, $liquid);
        }

        return Html2Text::convert($html, ['ignore_errors' => true]);
    }

    /**
     * The converter writes a link as Markdown, `[text](url)`. That is not
     * plain text, so each link becomes `text (url)` before the conversion.
     */
    private static function rewriteLinks(DOMDocument $document): void
    {
        $links = iterator_to_array($document->getElementsByTagName('a'));
        $textLinks = [];

        foreach ($links as $link) {
            if (trim($link->textContent) !== '') {
                $textLinks[$link->getAttribute('href')] = true;
            }
        }

        foreach ($links as $link) {
            $href = trim($link->getAttribute('href'));
            $label = trim($link->textContent);

            if ($label === '') {
                // A linked image next to a text link to the same page is noise.
                $label = self::imageLabel($link);
                $link->textContent = match (true) {
                    isset($textLinks[$link->getAttribute('href')]) => '',
                    $label === '' || $href === '' => $label.$href,
                    default => "{$label} ({$href})",
                };
            } elseif ($href !== '' && ! str_starts_with($href, '#') && ! self::showsUrl($label, $href)) {
                $link->appendChild($document->createTextNode(" ({$href})"));
            }

            while ($link->firstChild !== null) {
                $link->parentNode?->insertBefore($link->firstChild, $link);
            }

            $link->remove();
        }
    }

    private static function imageLabel(DOMElement $link): string
    {
        $title = trim($link->getAttribute('title'));

        if ($title !== '') {
            return $title;
        }

        return trim((string) $link->getElementsByTagName('img')->item(0)?->getAttribute('alt'));
    }

    private static function showsUrl(string $label, string $href): bool
    {
        return in_array($href, [$label, "mailto:{$label}", "tel:{$label}", "http://{$label}", "https://{$label}"], true);
    }

    /**
     * The editor puts a paragraph in each list item. The converter then writes
     * the text two lines below its bullet.
     */
    private static function flattenListItems(DOMDocument $document): void
    {
        foreach ($document->getElementsByTagName('li') as $item) {
            $isFirst = true;

            foreach (iterator_to_array($item->childNodes) as $child) {
                if (! $child instanceof DOMElement || $child->tagName !== 'p') {
                    continue;
                }

                if (! $isFirst) {
                    $item->insertBefore($document->createElement('br'), $child);
                }

                while ($child->firstChild !== null) {
                    $item->insertBefore($child->firstChild, $child);
                }

                $child->remove();
                $isFirst = false;
            }
        }
    }

    /**
     * The converter writes a rule as 63 hyphens, which wraps on a phone.
     */
    private static function shortenRules(DOMDocument $document): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('hr')) as $rule) {
            $rule->parentNode?->replaceChild($document->createElement('p', '---'), $rule);
        }
    }
}
