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
            $fail($this->message($error));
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
     * The engine text names the problem in code words. Only the sandbox
     * refusals, an unknown tag and a range, keep a fixed text of their own.
     */
    private function message(string $error): string
    {
        preg_match('/^The Liquid code has an error(?: on line (\d+))?: (.*)$/s', $error, $match);
        [$line, $detail] = [$match[1] ?? '', $match[2] ?? ''];

        if (preg_match("/^Unknown tag '(\w+)'$/", $detail, $tag) === 1 && ! str_starts_with($tag[1], 'end')) {
            return "The :attribute is not valid Liquid. The {% {$tag[1]} %} tag is not available in email content.";
        }

        if (str_starts_with($detail, 'A range ')) {
            return 'The :attribute is not valid Liquid. '.$detail;
        }

        return $this->showsLine && $line !== ''
            ? "The :attribute is not valid Liquid on line {$line}. ".self::HINT
            : 'The :attribute is not valid Liquid. '.self::HINT;
    }
}
