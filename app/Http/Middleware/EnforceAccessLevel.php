<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a write request from a Viewer or from an API token without the
 * write ability. Refuses every request from an API token without the read
 * ability. A route that only reads data through a POST passes `read`.
 */
class EnforceAccessLevel
{
    /**
     * The dashboard shows this text in a toast and in the banner of a Viewer.
     */
    public const string VIEW_ONLY_MESSAGE = 'You have view-only access. Ask an admin to change your role to edit.';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $level = null): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $needsWrite = $level !== 'read' && ! $request->isMethodSafe();

        if ($needsWrite && ! $user->hasWriteAccess()) {
            // A dashboard save stays on its page and shows a toast. A 403
            // page opens a dialog that does not say if the work was saved.
            if ($request->hasHeader('X-Inertia')) {
                return back(303)->with('error', self::VIEW_ONLY_MESSAGE);
            }

            abort(403, 'You have read-only access.');
        }

        if (! $user->hasReadAccess()) {
            abort(403, 'This API token has no read access.');
        }

        return $next($request);
    }
}
