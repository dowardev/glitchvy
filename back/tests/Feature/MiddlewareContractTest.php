<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateProjectApiKey;
use App\Http\Middleware\ThrottleFirstPartyRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/**
 * The order the middleware runs in is not the order the routes declare it
 * in: Illuminate\Routing\SortedMiddleware reorders the stack with the
 * global priority list of the HTTP kernel. The rules in
 * back/bootstrap/app.php insert a middleware next to an anchor class of
 * that list, so the invariants the routes depend on hold only while those
 * anchors are there. These tests pin the list and the stateful stack it
 * carries, so a framework upgrade that moves an anchor fails here
 * instead of silently undoing the rules.
 */
class MiddlewareContractTest extends TestCase
{
    /**
     * The effective global middleware priority list.
     *
     * @return array<int, string>
     */
    private function priorityList(): array
    {
        return $this->app->make(Kernel::class)->getMiddlewarePriority();
    }

    /**
     * The middleware the stateful middleware injects at runtime, with the
     * closure it prepends removed.
     *
     * @return array<int, string>
     */
    private function frontendMiddlewareStack(): array
    {
        $middleware = new EnsureFrontendRequestsAreStateful();
        $method = new \ReflectionMethod($middleware, 'frontendMiddleware');

        return array_values(array_filter(
            $method->invoke($middleware),
            fn ($item) => is_string($item),
        ));
    }

    /**
     * The position of a middleware in the effective priority list.
     *
     * A middleware that is not in the list has no position: the lookup
     * returns false, and comparing against it would read the missing
     * middleware as the first one of the list and let the ordering
     * assertions pass.
     *
     * @param  array<int, string>  $priority
     */
    private function positionOf(array $priority, string $middleware): int
    {
        $position = array_search($middleware, $priority, true);

        $this->assertNotFalse(
            $position,
            "The middleware {$middleware} is missing from the middleware priority list",
        );

        return $position;
    }

    /**
     * The ordering the rules in back/bootstrap/app.php have to keep.
     *
     * @param  array<int, string>  $priority
     */
    private function assertPriorityOrder(array $priority): void
    {
        // 1. The project API key authentication runs before the ingest
        //    throttle, so the per project limiter can read the "project"
        //    attribute the middleware resolves.
        $this->assertLessThan(
            $this->positionOf($priority, ThrottleRequests::class),
            $this->positionOf($priority, AuthenticateProjectApiKey::class),
            'The project API key authentication must run before the ingest throttle',
        );

        // 2. The first party throttle runs before the stateful
        //    middleware, so a refused request never opens a session.
        $this->assertLessThan(
            $this->positionOf($priority, EnsureFrontendRequestsAreStateful::class),
            $this->positionOf($priority, ThrottleFirstPartyRequests::class),
            'The first party throttle must run before the stateful middleware',
        );
    }

    /**
     * The API routes that carry the stateful middleware, and the ones
     * that do not.
     *
     * @return array{stateful: array<int, string>, stateless: array<int, string>}
     */
    private function statefulRoutes(): array
    {
        $router = $this->app->make('router');
        $stateful = [];
        $stateless = [];

        foreach ($router->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            $middleware = $router->resolveMiddleware($route->gatherMiddleware());

            if (in_array(EnsureFrontendRequestsAreStateful::class, $middleware, true)) {
                $stateful[] = $route->getName();
            } else {
                $stateless[] = $route->getName();
            }
        }

        sort($stateful);
        sort($stateless);

        return ['stateful' => $stateful, 'stateless' => $stateless];
    }

    public function test_the_priority_rules_keep_the_anchors_they_depend_on(): void
    {
        $priority = $this->priorityList();

        // Each rule in back/bootstrap/app.php inserts a middleware next to
        // an anchor class of the list. When the anchor is not there, the
        // framework appends the middleware at the end of the list instead
        // of inserting it next to the anchor, and the invariant the rule
        // protects is gone.
        foreach ([
            HandlePrecognitiveRequests::class,
            ThrottleRequests::class,
            EnsureFrontendRequestsAreStateful::class,
        ] as $anchor) {
            $this->assertContains(
                $anchor,
                $priority,
                "The anchor {$anchor} is missing from the middleware priority list",
            );
        }

        // The two rules that pin the order of the custom middleware only
        // apply while the custom middleware itself is in the list.
        foreach ([
            AuthenticateProjectApiKey::class,
            ThrottleFirstPartyRequests::class,
        ] as $middleware) {
            $this->assertContains(
                $middleware,
                $priority,
                "The middleware {$middleware} is missing from the middleware priority list",
            );
        }

        // 1. The project API key authentication runs before the ingest
        //    throttle, so the per project limiter can read the "project"
        //    attribute the middleware resolves.
        $this->assertPriorityOrder($priority);
    }

    public function test_the_priority_position_lookup_rejects_a_missing_middleware(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this->positionOf($this->priorityList(), 'App\\Http\\Middleware\\NotInThePriorityList');
    }

    public function test_the_ordering_check_rejects_a_list_without_the_custom_middleware(): void
    {
        $priority = array_values(array_filter(
            $this->priorityList(),
            fn (string $middleware): bool => $middleware !== AuthenticateProjectApiKey::class,
        ));

        $this->expectException(AssertionFailedError::class);

        $this->assertPriorityOrder($priority);
    }

    public function test_the_stateful_middleware_injects_the_web_stack(): void
    {
        // The stack the stateful middleware runs at runtime: without it a
        // regression that drops the cookie encryption, the session or the
        // CSRF check would not show up anywhere.
        $this->assertSame([
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \App\Http\Middleware\SkipCsrfForLogout::class,
            \Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        ], $this->frontendMiddlewareStack());
    }

    public function test_the_stateful_routes_are_the_ones_that_carry_the_web_stack(): void
    {
        $routes = $this->statefulRoutes();

        // The browser facing routes answer with a session, so they carry
        // the stateful middleware and the stack it injects.
        $this->assertSame([
            'auth.login',
            'auth.logout',
            'auth.me',
            'demo-data.store',
            'glitchvy.csrf-cookie',
            'glitchvy.errors.index',
            'glitchvy.errors.show',
            'glitchvy.errors.status',
            'glitchvy.issues.index',
            'glitchvy.issues.show',
            'glitchvy.issues.status',
            'glitchvy.screenshot.show',
            'projects.api-keys.index',
            'projects.api-keys.store',
            'projects.index',
            'projects.store',
        ], $routes['stateful']);

        // The ingestion routes answer with a project API key: they never
        // open a session.
        $this->assertSame([
            'glitchvy.errors.store',
            'glitchvy.screenshot.upload',
        ], $routes['stateless']);
    }
}
