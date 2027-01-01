<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The content rules of a subject, a preview text and a body. Each form
 * request and MCP tool that saves content gets its rule objects here, so
 * every save path checks the same Liquid and conditional sections. The
 * caller keeps its own presence, type and size rules.
 *
 * $stored is the value that the record has now, never a request value.
 * A create passes null.
 */
class ContentFieldRules
{
    /**
     * @return list<ValidationRule>
     */
    public static function subject(?string $stored = null): array
    {
        return [new ValidLiquid($stored, showsLine: false)];
    }

    /**
     * @return list<ValidationRule>
     */
    public static function previewText(?string $stored = null): array
    {
        return [new SafeHtml, new ValidLiquid($stored, showsLine: false)];
    }

    /**
     * The body of a newsletter ($templated) or a sequence step.
     *
     * @return list<ValidationRule>
     */
    public static function htmlBody(?string $stored = null, bool $templated = false): array
    {
        return [$templated ? new SafeTemplatedHtml : new SafeHtml, ...self::liquidBody($stored)];
    }

    /**
     * @return list<ValidationRule>
     */
    public static function blockBody(?string $stored = null): array
    {
        return [new SafeHtml, ...self::liquidBody($stored, ValidContentConditions::BLOCK)];
    }

    /**
     * @return list<ValidationRule>
     */
    public static function templateBody(?string $stored = null): array
    {
        return [new SafeHtml, new ContainsContentSlot, ...self::liquidBody($stored, ValidContentConditions::TEMPLATE)];
    }

    /**
     * The Liquid and conditional section rules of a body, with no HTML check.
     * The opt-in email of a list uses them alone. With a $refusal, the body
     * cannot have a conditional section.
     *
     * @return list<ValidationRule>
     */
    public static function liquidBody(?string $stored = null, ?string $refusal = null): array
    {
        return [new ValidLiquid($stored), new ValidContentConditions($stored, $refusal)];
    }
}
