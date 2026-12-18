<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * The values that the appearance setting stores in the cookie.
     *
     * @var list<string>
     */
    private const APPEARANCES = ['light', 'dark', 'system'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        View::share('appearance', self::fromRequest($request));

        return $next($request);
    }

    /**
     * The appearance that the cookie of the request selects. An unknown value
     * gives `system`, so the cookie cannot put script in the page. The error
     * pages also call this, because a request with no route skips this
     * middleware.
     */
    public static function fromRequest(Request $request): string
    {
        $appearance = $request->cookie('appearance');

        return in_array($appearance, self::APPEARANCES, true) ? $appearance : 'system';
    }
}
