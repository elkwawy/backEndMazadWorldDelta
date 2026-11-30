<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureClientVerified;
use App\Http\Middleware\EnsureSellerApproved;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\RunSchedulerOnTraffic;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
|--------------------------------------------------------------------------
| Phase 4: Laravel 12 application bootstrap.
|--------------------------------------------------------------------------
|
| Laravel 11/12 replaced the old app/Http/Kernel.php and
| app/Console/Kernel.php (both deleted in this phase) with this
| single configuration file. The framework now provides the default
| global middleware (TrustProxies, HandleCors, maintenance mode,
| ValidatePostSize, TrimStrings, ConvertEmptyStringsToNull) and the
| default web/api middleware groups, so they are no longer listed
| here. The only additions are the ones this project needs:
|
| - the 'admin' middleware alias (EnsureAdmin, Phase 0 role gate);
| - EnsureFrontendRequestsAreStateful at the front of the api group,
|   so Sanctum SPA authentication keeps working as before;
| - the API error envelope (Phase 3), re-registered here as render
|   callbacks. This is the ONLY error-rendering path: the old
|   app/Exceptions/Handler.php was DELETED in the Low fixes
|   (L10) - Laravel 12 never auto-discovers it, so keeping it
|   only duplicated the envelope in a dead file.
| - Wave 1 (H7): the broadcasting auth route (/broadcasting/auth)
|   runs under auth:site,api,seller, so API clients authenticating with a
|   Sanctum token (site clients AND admin users AND sellers) can authorise the
|   private auction.{id} channel. See withBroadcasting() below.
|
*/

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Wave 1 (H7): the broadcasting auth route (/broadcasting/auth)
    // is registered here - NOT via Broadcast::routes() in
    // routes/channels.php, which would register it a second time.
    // This is the Laravel 11/12 equivalent of that call: the
    // channels file is loaded, and the auth route runs under
    // auth:site,api,seller (tries the site guard, then api, then
    // seller) instead of the default web guard, so Sanctum token
    // clients can subscribe to the private auction.{id} channel.
    // The route keeps its default prefix, so it stays POST
    // /broadcasting/auth. The channel callback receives the
    // authenticated Client (or User, or Seller) because the auth
    // middleware sets the successful guard as the default for the
    // request.
    // Medium fixes (M18): the seller guard was added so sellers
    // can subscribe to their own auctions' live channels - before
    // this, a seller token got 401 here even though the channel
    // itself accepts any authenticated user.
    // High fixes (H9): throttle:60,1 on the auth route as well -
    // it is an authentication entry point and was unthrottled.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['auth:site,api,seller', 'throttle:60,1']])
    ->withMiddleware(function (Middleware $middleware) {
        // InfinityFree deploy: the one-time installer is a
        // server-to-server POST from curl, not a browser form —
        // and its 128-bit URL token IS the authentication — so
        // it is excluded from CSRF. The cron routes are GET and
        // need no exclusion.
        $middleware->validateCsrfTokens(except: [
            'install/*',
        ]);

        // InfinityFree deploy: free hosting has no cron, and its
        // JavaScript bot-challenge blocks every external cron
        // service (cron-job.org got the challenge page, not the
        // endpoints' JSON — verified 2026-11-28). Real browsers
        // pass the challenge, so the scheduler runs on visitor
        // traffic instead, at most once a minute. See
        // RunSchedulerOnTraffic for the full reasoning and limits.
        $middleware->append(RunSchedulerOnTraffic::class);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            // Wave Final (super admin): owner-only gate for user
            // management and platform settings.
            'super_admin' => EnsureSuperAdmin::class,
            // High fixes (H10): seller-approved and client-verified
            // gates for the /seller/* and /site/* write endpoints.
            'seller.approved' => EnsureSellerApproved::class,
            'client.verified' => EnsureClientVerified::class,
            // Low fixes (L16): Sanctum token abilities. These
            // aliases are NOT registered by Sanctum itself (its
            // provider only configures the guard) - without them
            // 'ability:bid' in a route throws at dispatch, so
            // they are registered here. 'ability' requires ALL
            // listed abilities, 'abilities' requires ANY one of
            // them. A missing ability throws Sanctum's
            // MissingAbilityException, which extends
            // AuthorizationException, so the 403 envelope below
            // catches it - no extra render callback needed.
            'ability' => CheckAbilities::class,
            'abilities' => CheckForAnyAbility::class,
        ]);

        // High fixes (H9): the global `api` limiter (60/min,
        // defined in AppServiceProvider::boot) was NEVER applied:
        // the Laravel 12 default `api` group only includes
        // 'throttle:api' when throttleApi() is called, and no one
        // called it - so every endpoint ran unthrottled. Enabling
        // it here makes the 60/min per-user-or-IP cap real.
        $middleware->throttleApi();

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Phase 3 envelope, registered here as render callbacks
        // for the Laravel 12 bootstrap (Low fixes, L10: the old
        // app/Exceptions/Handler.php is deleted - this is the
        // only render path). API requests only; web requests keep
        // Laravel's default handling (return null to fall through).
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'data' => ['errors' => $e->errors()],
            ], 422);
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => 'Resource not found',
                'data' => null,
            ], 404);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
                'data' => null,
            ], 401);
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => 'Forbidden.',
                'data' => null,
            ], 403);
        });

        $exceptions->render(function (HttpException $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'HTTP error',
                'data' => null,
            ], $e->getStatusCode());
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return null;
            }

            // This callback only runs for exceptions no earlier render
            // callback handled, so here it is the generic 500 case.
            // Low fixes (L14): the message is ALWAYS the generic
            // 'Server error', even when APP_DEBUG=true - the old
            // code returned the real exception message in debug
            // mode, and a deploy with APP_DEBUG=true by mistake
            // leaked internal messages (sometimes query fragments)
            // in every 500 response. The exception itself is still
            // reported (logged) by Laravel's report pipeline -
            // this callback only controls what the API caller sees.
            return response()->json([
                'success' => false,
                'message' => 'Server error',
                'data' => null,
            ], 500);
        });
    })
    ->create();
