<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse an API request that says its body is JSON when the body does not
 * decode.
 *
 * Laravel reads a broken JSON body as an empty body. Then a create endpoint
 * that accepts `{}` made a record from a request that the client wrote wrong.
 * An empty body is not refused.
 */
class RejectInvalidJsonBody
{
    public const MESSAGE = 'The request body is not valid JSON. Correct the JSON and send the request again.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson()) {
            $body = $request->getContent();

            if (trim($body) !== '' && ! json_validate($body)) {
                return response()->json(['message' => self::MESSAGE], Response::HTTP_BAD_REQUEST);
            }
        }

        return $next($request);
    }
}
