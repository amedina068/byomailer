<?php

namespace App\Rules;

use App\Support\Liquid;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Refuses a value only when it has a `{%` tag and is not valid Liquid.
 *
 * Text from before Liquid, for example `{{ first name }}`, has no tag, so it
 * saves and sends the old way. A value that is identical to the stored value
 * of the record also saves, so an old draft always stays savable. The stored
 * value comes from the record, never from the request.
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

        if ($error !== null) {
            $fail($this->message($error));
        }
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
