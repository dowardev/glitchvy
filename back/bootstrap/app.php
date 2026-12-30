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
// env file of the mode, the default.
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

$app = Application::configure(basePath: dirname(__DIR__))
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

// The file of the mode is the file that the application reads (GitHub
// issue #63): Laravel loads the generic env file when nothing says
// otherwise, and that file does not decide anything anymore. The file is
// named here, before the framework loads any env file, and the
// environment of the application is published as the mode, so both agree.
glitchvy_env_force_mode_file($app);

$mode = glitchvy_env_mode();
$argv = $_SERVER['argv'] ?? [];
$isServe = is_array($argv) && glitchvy_env_command($argv) === 'serve';

// A file of the mode that does not exist leaves the application without
// an env file: the console says which file is missing, so the cause is
// not a mystery. The report goes to the log of the server when the
// application runs under a web server, because a production deploy that
// does not publish the file of the mode fails without saying why.
//
// The mode of the tests is not reported: the suite reads its env from the
// runner (phpunit.xml), not from a file of the machine.
if ($mode !== 'testing') {
    $notice = glitchvy_env_mode_file_notice(dirname(__DIR__), $mode);

    if ($notice !== null) {
        error_log($notice);
    }
}

// The declarations that the ignored files hold are reported: they are not
// applied silently, so a developer that moved a declaration to the
// generic file knows that it is not in effect.
if ($isServe) {
    foreach (glitchvy_env_ignored_report(dirname(__DIR__), $mode) as $line) {
        fwrite(STDOUT, $line.PHP_EOL);
    }
}

return $app;
