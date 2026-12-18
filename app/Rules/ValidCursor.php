<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Pagination\Cursor;

/**
 * Accept only a cursor that a list endpoint made.
 *
 * Laravel reads a cursor that does not decode as no cursor and returns the
 * first page. A cursor that decodes but has no value for a sort column makes
 * the query fail. Name each sort column of the endpoint.
 */
class ValidCursor implements ValidationRule
{
    public const MESSAGE = 'The cursor is not valid. Use the next_cursor or prev_cursor value from the last page.';

    /**
     * @var list<string>
     */
    private array $columns;

    public function __construct(string ...$columns)
    {
        $this->columns = array_values($columns);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        $cursor = Cursor::fromEncoded($value);

        if ($cursor === null) {
            $fail(self::MESSAGE);

            return;
        }

        $parameters = $cursor->toArray();

        foreach ($this->columns as $column) {
            if (! array_key_exists($column, $parameters) || ! (is_scalar($parameters[$column]) || $parameters[$column] === null)) {
                $fail(self::MESSAGE);

                return;
            }
        }
    }
}
