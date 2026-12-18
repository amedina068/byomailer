<?php

namespace App\Rules;

use App\Support\Liquid;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Refuses a value only when it has a `{%` tag and is not valid Liquid.
 *
 * The field takes Liquid: `{{ variable }}` outputs with filters, for example
 * `{{ name | default: "friend" }}`, and the `{% if %}`, `{% unless %}`,
 * `{% case %}` and `{% for %}` tags. An output with an unknown filter, for
 * example `{{ x | bad }}`, has no tag, so it saves and sends the old way.
 *
 * Text from before Liquid, for example `{{ first name }}`, has no tag, so it
 * saves and sends the old way. An old draft with tag-like text, for example
 * `{% off %}`, also stays savable: when the stored value is not valid Liquid,
 * a value with the same tags in the same order saves. The editor and the
 * input trim can change the other bytes. The stored value comes from the
 * record, never from the request.
 */
class ValidLiquid implements ValidationRule
{
    private const HINT = 'Check that each {% if %} and {% for %} has its closing tag.';

    /**
     * The tags that are valid only inside another tag, with that tag.
     */
    private const INNER_TAGS = ['else' => 'if', 'elsif' => 'if', 'when' => 'case'];

    /**
     * @param  bool  $showsLine  False for a subject and a preview text: they have one line.
     */
    public function __construct(
        private readonly ?string $stored = null,
        private readonly bool $showsLine = true,
    ) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_contains($value, '{%') || $value === $this->stored) {
            return;
        }

        $error = Liquid::error($value);

        if ($error !== null && ! $this->keepsInvalidStoredTags($value)) {
            $fail($this->message($attribute, $error));
        }
    }

    /**
     * True when the author did not add, remove or change a tag of a stored
     * value that is not valid Liquid.
     */
    private function keepsInvalidStoredTags(string $value): bool
    {
        return $this->stored !== null
            && self::tags($value) === self::tags($this->stored)
            && Liquid::error($this->stored) !== null;
    }

    /**
     * The `{% %}` tags in order. Entities are decoded as the engine decodes
     * them, and the spaces inside a tag are collapsed.
     *
     * @return list<string>
     */
    private static function tags(string $content): array
    {
        preg_match_all('/\{%.*?%\}/s', $content, $matches);

        return array_map(fn (string $tag): string => trim((string) preg_replace('/\s+/', ' ', str_replace(
            "\u{00A0}",
            ' ',
            html_entity_decode($tag, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ))), $matches[0]);
    }

    /**
     * The engine text names the problem in code words. The message names the
     * part of the email in plain words and says which tag is wrong. It has
     * the line number only where the author can see lines: the API and MCP.
     * The dashboard sends each save as an Inertia request, and its visual
     * editors have no line numbers.
     */
    private function message(string $attribute, string $error): string
    {
        preg_match('/^The Liquid code has an error(?: on line (\d+))?: (.*)$/s', $error, $match);
        [$line, $detail] = [$match[1] ?? '', $match[2] ?? ''];
        $where = $this->showsLine && $line !== '' && ! request()->inertia() ? " on line {$line}" : '';

        return 'The '.self::part($attribute)." is not valid Liquid{$where}. ".self::problem($detail);
    }

    /**
     * The part of the email that the author sees, never the field key.
     */
    private static function part(string $attribute): string
    {
        return match (true) {
            str_contains($attribute, 'subject') => 'subject',
            str_contains($attribute, 'preview_text') => 'preview text',
            default => 'email content',
        };
    }

    /**
     * What is wrong, with the name of the tag. An engine text with no known
     * shape gets the general hint.
     */
    private static function problem(string $detail): string
    {
        if (preg_match("/^'(\w+)' tag was never closed$/", $detail, $tag) === 1) {
            return "A {% {$tag[1]} %} tag has no closing {% end{$tag[1]} %} tag.";
        }

        if (preg_match("/^Unknown tag '(\w+)'$/", $detail, $tag) === 1) {
            return match (true) {
                isset(self::INNER_TAGS[$tag[1]]) => "A {% {$tag[1]} %} tag must be between {% ".self::INNER_TAGS[$tag[1]].' %} and {% end'.self::INNER_TAGS[$tag[1]].' %}.',
                preg_match('/^end(\w+)$/', $tag[1], $opening) === 1 => "A {% {$tag[1]} %} tag has no opening {% {$opening[1]} %} tag.",
                default => "The {% {$tag[1]} %} tag is not available in email content.",
            };
        }

        return str_starts_with($detail, 'A range ') ? $detail : self::HINT;
    }
}
