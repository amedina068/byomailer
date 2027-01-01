<?php

namespace App\Support;

/**
 * Compares one custom attribute of a contact for the "attribute" condition
 * of a visual automation.
 *
 * A missing attribute, a null value and a blank text are "not set". Only
 * "not_equals" and "is_not_set" match an attribute that is not set. Text
 * comparisons ignore case and the spaces at the start and the end, as the
 * MySQL collation of the audience filters does. The comparison is numeric
 * only when both sides are numbers. "greater_than" and "less_than" need two
 * numbers, else they do not match. An unknown operator never matches.
 */
class ContactAttributeCondition
{
    public const OPERATORS = ['equals', 'not_equals', 'contains', 'is_set', 'is_not_set', 'greater_than', 'less_than'];

    /** The operators that do not read `attribute_value`. */
    public const VALUELESS_OPERATORS = ['is_set', 'is_not_set'];

    /** The operators that need a number in `attribute_value`. */
    public const NUMERIC_OPERATORS = ['greater_than', 'less_than'];

    /**
     * @param  array<array-key, mixed>|null  $attributes
     */
    public static function matches(?array $attributes, string $key, string $operator, mixed $expected): bool
    {
        $actual = self::read($attributes ?? [], $key);
        $expected = is_scalar($expected) ? trim((string) $expected) : '';

        return match ($operator) {
            'is_set' => $actual !== null,
            'is_not_set' => $actual === null,
            'equals' => $actual !== null && self::same($actual, $expected),
            'not_equals' => $actual === null || ! self::same($actual, $expected),
            'contains' => $actual !== null && $expected !== '' && mb_stripos($actual, $expected) !== false,
            'greater_than' => self::numbers($actual, $expected) && (float) $actual > (float) $expected,
            'less_than' => self::numbers($actual, $expected) && (float) $actual < (float) $expected,
            default => false,
        };
    }

    /**
     * The stored value as trimmed text, or null when it is not set.
     *
     * @param  array<array-key, mixed>  $attributes
     */
    private static function read(array $attributes, string $key): ?string
    {
        $value = $attributes[$key] ?? null;

        $text = match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };

        $text = trim($text);

        return $text === '' ? null : $text;
    }

    private static function same(string $actual, string $expected): bool
    {
        if (self::numbers($actual, $expected)) {
            return (float) $actual === (float) $expected;
        }

        return mb_strtolower($actual) === mb_strtolower($expected);
    }

    private static function numbers(?string $actual, string $expected): bool
    {
        return is_numeric($actual) && is_numeric($expected);
    }
}
