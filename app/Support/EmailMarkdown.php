<?php

namespace App\Support;

use App\Rules\SafeMarkdown;
use Illuminate\Support\Str;

/**
 * The Markdown input of the API and the MCP tools. An agent can send
 * `markdown_content` in place of `html_content`. The server converts it to
 * the HTML that the dashboard editor makes, with the same inline styles.
 */
class EmailMarkdown
{
    /**
     * Each Markdown field and the HTML field that it fills.
     */
    public const FIELDS = [
        'markdown_content' => 'html_content',
        'markdown_content_b' => 'html_content_b',
    ];

    /**
     * Convert GitHub-flavored Markdown to email HTML. Raw HTML stays.
     * Links with an unsafe scheme, for example `javascript:`, lose their
     * `href`. Each `{{ variable }}` placeholder stays as it is, also in a
     * link destination.
     */
    public static function toHtml(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }

        return TemplatePlaceholders::shield($markdown, fn (string $shielded): string => EmailElementDefaults::inline(
            trim((string) Str::markdown($shielded, ['allow_unsafe_links' => false])),
        ));
    }

    /**
     * The rules of a Markdown field. A request can send the Markdown field
     * or its HTML field, not both. On an update, pass the stored HTML of the
     * record: the HTML of the Markdown then keeps the stored Liquid tags of
     * an old draft.
     *
     * @return list<mixed>
     */
    public static function rules(string $markdownField, ?string $storedHtml = null): array
    {
        return [
            'sometimes',
            'nullable',
            'string',
            'max:'.SafeMarkdown::MAX_LENGTH,
            'prohibits:'.self::FIELDS[$markdownField],
            new SafeMarkdown($storedHtml),
        ];
    }

    /**
     * Replace each Markdown field in validated input with its HTML field.
     * Empty Markdown clears the body, the same as empty HTML. When the
     * request also sends the HTML field, `prohibits` lets only one of the
     * two have a value, and the field with the value wins.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function resolve(array $validated): array
    {
        foreach (self::FIELDS as $markdownField => $htmlField) {
            if (! array_key_exists($markdownField, $validated)) {
                continue;
            }

            $markdown = (string) $validated[$markdownField];
            unset($validated[$markdownField]);

            if ($markdown === '' && array_key_exists($htmlField, $validated)) {
                continue;
            }

            $validated[$htmlField] = self::toHtml($markdown);
        }

        return $validated;
    }
}
