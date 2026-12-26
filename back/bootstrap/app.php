<?php

use App\Http\Middleware\AuthenticateProjectApiKey;
use App\Http\Middleware\RefreshDevRuntimeOrigins;
use App\Http\Middleware\ThrottleFirstPartyRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// The resolution of the development ports (GitHub issue #62) runs BEFORE
// Laravel loads the env files: the repository of Laravel is immutable, so
// the values that are published here (SERVER_PORT, FRONTEND_URL) survive
// the load and the chain of the issue decides the port: the shell, the
// env file of the mode, the generic env file, the default.
//
// The frontend resolves the same way (front/config/devPorts.ts), so the
// dev server, the proxy, the stop script and the documentation all read
// the same port.
//
// The runtime channel (back/bootstrap/env-runtime.php) is what the two
// sides of the monorepo share when a value lives in the command line of
// a server: the server publishes the mode and the port it really uses,
// and the other side reads it.
require_once __DIR__.'/env-mode.php';
require_once __DIR__.'/env-port.php';
require_once __DIR__.'/env-runtime.php';

glitchvy_apply_env_port();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The origins that the running dev server really serves join the
        // allowlist of the API before the CORS middleware reads it: the
        // publication of the dev server can appear after this server
        // booted.
        $middleware->prepend(RefreshDevRuntimeOrigins::class);

        // The stateful stack is applied per route (see routes/api.php),
        // after the throttle that must run before a session is started.
        //
        // The order the routes declare their middleware in is NOT the
        // order they run in: Illuminate\Routing\SortedMiddleware reorders
        // the stack using the global middleware priority list. These
        // three rules pin the two invariants the routes depend on:
        //
        // 1. AuthenticateProjectApiKey runs BEFORE the ingest throttle,
        //    so the per-project limiter can read the "project" attribute
        //    the middleware resolves.
        // 2. ThrottleFirstPartyRequests runs BEFORE
        //    EnsureFrontendRequestsAreStateful, which injects the Sanctum
        //    web stack (EncryptCookies, AddQueuedCookiesToResponse,
        //    StartSession, VerifyCsrfToken): a refused request must not
        //    open a session.
        // 3. EnsureFrontendRequestsAreStateful is registered in the list
        //    before Sanctum prepends it, so that prepend becomes a no-op
        //    and the order above survives.
        //
        // Argument order of prependToPriorityList($before, $prepend):
        // Laravel positions the SECOND argument ($prepend) BEFORE the first
        // one ($before) in the global priority list, and that list is the
        // order in which the middleware stack actually runs.
        $middleware->prependToPriorityList(HandlePrecognitiveRequests::class, EnsureFrontendRequestsAreStateful::class);
        $middleware->prependToPriorityList(EnsureFrontendRequestsAreStateful::class, ThrottleFirstPartyRequests::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateProjectApiKey::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
