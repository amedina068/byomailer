<?php

namespace App\Support\ContentConditions;

use JsonException;

/**
 * Reads and checks the value of a data-bm-condition attribute. A condition
 * is a JSON list of audience filters with the categories attributes, tags,
 * lists and topics, or a {"segment_id": n} object. Its key is "c_" plus the
 * full sha256 hex (64 characters) of the canonical JSON (object keys sorted,
 * no spaces). A shorter key can be collided, and the save rule uses the key
 * as the identity of a condition.
 */
class ConditionValue
{
    public const MAX_FILTERS = 10;

    public const MAX_VALUE_BYTES = 4096;

    public const CATEGORIES = ['attributes', 'tags', 'lists', 'topics'];

    private const LIQUID_ERROR = 'a condition cannot contain {{ or {%.';

    /**
     * Read the data-bm-condition attributes of section $number. The Liquid
     * check runs on the decoded value and again on the canonical JSON, which
     * catches a JSON-escaped brace.
     *
     * @param  list<array{string, string, bool}>  $attributes
     * @return array{condition: array<array-key, mixed>|null, key: string|null, error: string|null}
     */
    public static function read(int $number, array $attributes): array
    {
        $fail = fn (string $message): array => ['condition' => null, 'key' => null, 'error' => "Section {$number}: {$message}"];

        if (count($attributes) > 1) {
            return $fail('a section can have only one data-bm-condition attribute.');
        }

        [, $raw, $quoted] = $attributes[0];

        if (! $quoted) {
            return $fail('put the data-bm-condition value in quotes.');
        }

        $value = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        if (self::hasLiquid($value)) {
            return $fail(self::LIQUID_ERROR);
        }

        try {
            $condition = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $fail('the condition is not valid JSON.');
        }

        $error = self::shapeError($condition, ltrim($value)[0] ?? '');

        if ($error !== null) {
            return $fail($error);
        }

        $canonical = json_encode(self::canonical($condition), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (self::hasLiquid($canonical)) {
            return $fail(self::LIQUID_ERROR);
        }

        return ['condition' => $condition, 'key' => 'c_'.hash('sha256', $canonical), 'error' => null];
    }

    /**
     * The shape error of a decoded condition, or null. $first is the first
     * character of the JSON. It tells a {} object from a [] list, because
     * json_decode gives a PHP array for both.
     */
    private static function shapeError(mixed $condition, string $first): ?string
    {
        if (! is_array($condition) || $condition === []) {
            return 'the condition has no filters.';
        }

        if ($first === '{') {
            if (array_keys($condition) !== ['segment_id']) {
                return 'use {"segment_id": n} for a segment.';
            }

            return is_int($condition['segment_id']) && $condition['segment_id'] > 0 ? null : 'segment_id must be a positive whole number.';
        }

        if (count($condition) > self::MAX_FILTERS) {
            return 'a condition can have at most '.self::MAX_FILTERS.' filters.';
        }

        foreach ($condition as $filter) {
            $category = is_array($filter) ? ($filter['category'] ?? '') : '';

            if ($category === 'segment') {
                return 'use {"segment_id": n} for a segment.';
            }

            if (! in_array($category, self::CATEGORIES, true)) {
                return 'the category "'.(is_string($category) ? $category : '').'" cannot be used in a condition.';
            }

            if (self::hasLongString($filter)) {
                return 'a filter value can have at most '.self::MAX_VALUE_BYTES.' bytes.';
            }
        }

        return null;
    }

    private static function hasLongString(mixed $value): bool
    {
        if (is_string($value)) {
            return strlen($value) > self::MAX_VALUE_BYTES;
        }

        return is_array($value) && array_filter($value, self::hasLongString(...)) !== [];
    }

    private static function hasLiquid(string $value): bool
    {
        return str_contains($value, '{{') || str_contains($value, '{%');
    }

    /**
     * Sort the keys of every JSON object. The order of a list stays.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
