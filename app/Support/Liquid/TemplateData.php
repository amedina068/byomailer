<?php

namespace App\Support\Liquid;

use App\Support\Liquid;
use App\Support\QueryStringJoiner;

/**
 * Turns the flat template data of a contact into the nested data of a render.
 */
class TemplateData
{
    /**
     * A key `address.city` becomes `address` with the key `city`. A value that
     * is not text, a number or a list is dropped, so a template cannot reach a
     * PHP object. A text longer than the output limit is cut to that limit.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function nest(array $data): array
    {
        $data = array_filter(
            $data,
            fn (mixed $value, string|int $key): bool => ! str_ends_with((string) $key, QueryStringJoiner::SEPARATOR_SUFFIX),
            ARRAY_FILTER_USE_BOTH,
        );
        $data = QueryStringJoiner::withSeparators($data);

        uksort($data, fn (string|int $a, string|int $b): int => substr_count((string) $a, '.') <=> substr_count((string) $b, '.'));

        $nested = [];

        foreach ($data as $key => $value) {
            $segments = explode('.', (string) $key);
            $last = array_pop($segments);
            $target = &$nested;

            foreach ($segments as $segment) {
                $target[$segment] ??= [];

                if (! is_array($target[$segment])) {
                    unset($target);

                    continue 2;
                }

                $target = &$target[$segment];
            }

            $target[$last] ??= self::clean($value);
            unset($target);
        }

        return $nested;
    }

    private static function clean(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::clean(...), $value);
        }

        // mb_strcut() copies the text, so a text inside the limit is not cut.
        if (is_string($value) && strlen($value) > Liquid::MAX_OUTPUT_BYTES) {
            return mb_strcut($value, 0, Liquid::MAX_OUTPUT_BYTES);
        }

        return is_scalar($value) ? $value : null;
    }
}
