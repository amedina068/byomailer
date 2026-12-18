<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only an admin of the account through. An Editor or a Viewer gets a 403.
 * It is the same check as the webhook settings. The routes behind it change
 * settings of the whole account: the AWS keys, the storage bucket and the
 * sending identities.
 */
class EnsureUserIsAdmin
{
    public const MESSAGE = 'Only an admin of the account can manage these settings.';

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) $request->user()?->isAdmin(), 403, self::MESSAGE);

        return $next($request);
    }
}
