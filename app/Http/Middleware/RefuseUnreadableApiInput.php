<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses API input that the app cannot read. Without this check, a broken
 * JSON body counts as an empty body, and an invalid `per_page` or `cursor`
 * gives the first page. The client then gets a 200 and does not see its error.
 */
class RefuseUnreadableApiInput
{
    /** The query parameters that hold a list of ids. */
    private const LIST_PARAMETERS = ['lists', 'tags', 'topics'];

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $body = $request->isJson() ? trim($request->getContent()) : '';

        if (! in_array($body, ['', 'null'], true) && ! is_array(json_decode($body, true))) {
            abort(400, 'The request body is not a valid JSON object. Nothing was changed.');
        }

        $errors = $request->isMethodSafe() ? $this->queryErrors($request) : [];

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $next($request);
    }

    /**
     * @return array<string, string>
     */
    private function queryErrors(Request $request): array
    {
        $errors = [];

        foreach ($request->query() as $name => $value) {
            if (is_array($value) && ! in_array($name, self::LIST_PARAMETERS, true)) {
                $errors[$name] = "The {$name} parameter must be one value, not a list.";
            }
        }

        $perPage = $request->query('per_page');

        if (is_string($perPage) && filter_var($perPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $errors['per_page'] = 'The per_page parameter must be a whole number from 1.';
        }

        $cursor = $request->query('cursor');

        if (is_string($cursor) && $cursor !== '' && Cursor::fromEncoded($cursor) === null) {
            $errors['cursor'] = 'The cursor is not valid. Use the value of meta.next_cursor or meta.prev_cursor.';
        }

        return $errors;
    }
}
