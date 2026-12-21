<?php

namespace App\Enums;

/**
 * How an audience filter combines its values. "all" needs each value,
 * "any" needs one value, and "none" excludes each value.
 */
enum FilterMode: string
{
    case All = 'all';
    case Any = 'any';
    case None = 'none';

    /**
     * The modes of a location filter. A contact has one country and one
     * timezone, so "all" has no use.
     *
     * @return list<self>
     */
    public static function forLocation(): array
    {
        return [self::Any, self::None];
    }

    /**
     * The keep rule of a stored filter. Audiences and conditional sections
     * both use it. It gives null when the filter must match no contact: no
     * value is usable, or the mode is all or none and one value is not
     * usable. In mode all or none, a dropped value makes the audience
     * larger. In mode any, it makes the audience smaller.
     *
     * @param  array<array-key, mixed>  $values
     * @param  array<array-key, mixed>  $usable
     * @return list<mixed>|null
     */
    public function keepUsable(array $values, array $usable): ?array
    {
        if ($usable === [] || ($this !== self::Any && count($usable) !== count($values))) {
            return null;
        }

        return array_values($usable);
    }
}
