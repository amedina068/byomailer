<?php

namespace App\Support\Liquid;

use App\Support\Liquid;
use Keepsuit\Liquid\Exceptions\ResourceLimitException;
use Keepsuit\Liquid\Filters\StandardFilters;
use Keepsuit\Liquid\Support\FilterCoercion;

/**
 * The standard filters that make a longer text or a longer list, with a
 * limit on the result. The render limits do not see a value inside a filter
 * chain. Without this limit, a short chain of `replace` filters uses all the
 * memory of PHP, and PHP stops with an error that no code can catch.
 *
 * A text result is limited to `Liquid::MAX_OUTPUT_BYTES` bytes, and a list
 * result to the same number of items. `replace` and `join` can grow a lot in
 * one call, so they check the length before they run. `remove`, `h` and
 * `base64_url_safe_encode` call a filter of this class, so they have the
 * limit too.
 */
class LimitedFilters extends StandardFilters
{
    public function append(mixed $input, mixed $append): string
    {
        return $this->limited(parent::append($input, $append));
    }

    public function prepend(mixed $input, mixed $prepend): string
    {
        return $this->limited(parent::prepend($input, $prepend));
    }

    public function replace(mixed $input, mixed $search, mixed $replace = ''): string
    {
        $input = FilterCoercion::toString($input);
        $search = FilterCoercion::toString($search);
        $replace = FilterCoercion::toString($replace);

        $matches = $search === '' ? mb_strlen($input) + 1 : substr_count($input, $search);
        $this->assertFits(strlen($input) + $matches * max(0, strlen($replace) - strlen($search)));

        return parent::replace($input, $search, $replace);
    }

    public function replaceFirst(mixed $input, mixed $search, mixed $replace = ''): string
    {
        return $this->limited(parent::replaceFirst($input, $search, $replace));
    }

    public function replaceLast(mixed $input, mixed $search, mixed $replace): string
    {
        return $this->limited(parent::replaceLast($input, $search, $replace));
    }

    public function join(mixed $input, mixed $glue = ' '): string
    {
        $support = $this->filterSupport();
        $glueLength = strlen($support->stringify($glue));
        $length = -$glueLength;

        foreach ($support->iterate($input) as $value) {
            $length += $glueLength + strlen($support->stringify($value));
            $this->assertFits($length);
        }

        return parent::join($input, $glue);
    }

    /**
     * @return list<mixed>
     */
    public function concat(mixed $input, mixed $join): array
    {
        if (is_countable($input) && is_countable($join)) {
            $this->assertFits(count($input) + count($join));
        }

        $result = parent::concat($input, $join);
        $this->assertFits(count($result));

        return $result;
    }

    public function escape(mixed $input): ?string
    {
        $result = parent::escape($input);

        return $result === null ? null : $this->limited($result);
    }

    public function escapeOnce(mixed $input): string
    {
        return $this->limited(parent::escapeOnce($input));
    }

    public function newlineToBr(mixed $input): string
    {
        return $this->limited(parent::newlineToBr($input));
    }

    public function urlEncode(mixed $input): string
    {
        return $this->limited(parent::urlEncode($input));
    }

    public function base64Encode(mixed $input): string
    {
        return $this->limited(parent::base64Encode($input));
    }

    private function limited(string $result): string
    {
        $this->assertFits(strlen($result));

        return $result;
    }

    /**
     * @throws ResourceLimitException
     */
    private function assertFits(int $length): void
    {
        if ($length > Liquid::MAX_OUTPUT_BYTES) {
            throw new ResourceLimitException;
        }
    }
}
