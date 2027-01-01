<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogoutDeactivatedUser;
use App\Http\Middleware\RedirectLoopbackHost;
use App\Http\Middleware\RedirectToSetup;
use App\Http\Middleware\RestrictHostToLinkRoutes;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\ValidateSignatureWithPreviousUrls;
use App\Models\MailList;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app TrustProxies reads `trustedproxies.proxies` for each
        // request, so the TRUSTED_PROXIES setting can change the list. The
        // default is the Cloudflare ranges. Then $request->ip() is the real
        // visitor and the per-IP limits of the link routes work.
        $middleware->replace(BaseTrustProxies::class, TrustProxies::class);

        $middleware->prepend(RestrictHostToLinkRoutes::class);

        // 127.0.0.1 and [::1] go to the APP_URL host, before the host check
        // above answers 404.
        $middleware->prepend(RedirectLoopbackHost::class);

        // Refuse frames from other sites and MIME sniffing on each response.
        $middleware->append(AddSecurityHeaders::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // `one-click-unsubscribe/*` is the RFC 8058 endpoint. Mailbox providers
        // POST to it with no cookies and no token, so CSRF verification would
        // answer 419 and Gmail/Yahoo would count that as a failed unsubscribe.
        // The human-facing `unsubscribe/*` form stays CSRF protected.
        $middleware->validateCsrfTokens(except: [
            'webhooks/ses',
            'one-click-unsubscribe/*',
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            RedirectToSetup::class,
            LogoutDeactivatedUser::class,
            // Ends a web session when the password of its user changed, for
            // example with byomailer:user:password.
            AuthenticateSession::class,
        ]);

        // Laravel sorts the route middleware by priority, and it moves `auth`
        // before each middleware that is not in the priority list. Without this
        // line, `auth` sends a deactivated user to the login form with no message.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, LogoutDeactivatedUser::class);
        // Signed links in emails sent before a host move keep the old host.
        // This `signed` also accepts the URLs in `app.previous_urls`.
        $middleware->alias([
            'signed' => ValidateSignatureWithPreviousUrls::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A form with an error keeps its input in the session, in plain text.
        // Laravel leaves out only the passwords.
        $exceptions->dontFlash(['secret_access_key', 'secret_key', 'token', 'code', 'recovery_code']);

        // The API and the MCP server always answer errors with JSON. Without
        // this, a client that does not send `Accept: application/json` gets
        // a redirect to the login page or an HTML error page.
        $rendersJson = fn (Request $request): bool => $request->is('api/*', 'mcp') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($rendersJson);

        // A cursor of another list, or of an old version, does not have the
        // order columns of this list.
        $exceptions->render(fn (UnexpectedValueException $exception, Request $request): ?JsonResponse => $request->is('api/*') && $request->query('cursor') !== null && str_contains($exception->getMessage(), 'in pagination item')
            ? response()->json([
                'message' => 'The cursor is not from this list. Start again from the first page.',
                'errors' => ['cursor' => ['The cursor is not from this list. Start again from the first page.']],
            ], 422)
            : null);

        // Name the missing record, not the PHP model class. This applies to
        // the API and to each dashboard request that asks for JSON.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) use ($rendersJson): ?JsonResponse {
            $missing = $exception->getPrevious();

            if (! $missing instanceof ModelNotFoundException || ! $rendersJson($request)) {
                return null;
            }

            $record = $missing->getModel() === MailList::class
                ? 'list'
                : Str::snake(class_basename($missing->getModel()), ' ');
            $ids = $missing->getIds();

            return response()->json([
                'message' => $ids === []
                    ? "The {$record} was not found."
                    : "No {$record} with ID ".implode(', ', $ids).' exists in this account.',
            ], 404);
        });

        // A dashboard page can stay open after its session ended. The next
        // save or visit of the page goes to the login page with a message.
        // After the login, the user goes back to the page.
        $sessionEnded = fn (string $loginUrl): RedirectResponse => redirect()
            ->guest($loginUrl, 303)
            ->with('status', 'Your session ended. Log in again.');

        $exceptions->render(function (AuthenticationException $exception, Request $request) use ($rendersJson, $sessionEnded): ?RedirectResponse {
            if ($rendersJson($request) || ! $request->hasHeader('X-Inertia')) {
                return null;
            }

            return $sessionEnded($exception->redirectTo($request) ?? route('login'));
        });

        // An expired CSRF token gives 419. With no session, the user must log
        // in again. With a live session, the page stays open with its edits.
        $exceptions->render(function (HttpException $exception, Request $request) use ($rendersJson, $sessionEnded): ?RedirectResponse {
            if ($exception->getStatusCode() !== 419 || $rendersJson($request) || ! $request->hasHeader('X-Inertia')) {
                return null;
            }

            if ($request->user() === null) {
                return $sessionEnded(route('login'));
            }

            return back(303)->with('error', 'The page expired. Save again to keep your changes.');
        });
    })->create();
