<?php

namespace App\Rules;

use App\Support\EmailMarkdown;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The SafeHtml, ValidLiquid and ValidContentConditions rules for a Markdown
 * body. Markdown can contain raw HTML, Liquid tags and sections, so this
 * rule converts the Markdown and runs the rules on the result. The HTML
 * gets the same size cap as `html_content`.
 */
class SafeMarkdown implements ValidationRule
{
    /**
     * The `max` of `html_content` (500 KB).
     */
    public const MAX_LENGTH = 524288;

    /**
     * @param  ?string  $storedHtml  The stored HTML of the record, for the ValidLiquid rule on an update.
     */
    public function __construct(private readonly ?string $storedHtml = null) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $html = EmailMarkdown::toHtml($value);

        if (mb_strlen($html) > self::MAX_LENGTH) {
            $fail('The :attribute is too long after the conversion to HTML. The HTML must not be greater than '.self::MAX_LENGTH.' characters.');

            return;
        }

        (new SafeHtml)->validate($attribute, $html, $fail);
        (new ValidLiquid($this->storedHtml))->validate($attribute, $html, $fail);
        (new ValidContentConditions($this->storedHtml))->validate($attribute, $html, $fail);
    }
}
