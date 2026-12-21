<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The suite exercises the real routes (back/routes/api.php, loaded by the
 * application bootstrap). This test pins the effective contract of those
 * routes: any addition, removal, rename or middleware reordering has to be
 * reflected here on purpose, instead of drifting unnoticed.
 */
class RouteContractTest extends TestCase
{
    /**
     * The API routes the application registers, with the middleware the
     * framework resolves for each one, in the order it runs them.
     *
     * @return Collection<string, array{methods: array<int, string>, uri: string, middleware: array<int, string>}>
     */
    private function apiRoutes(): Collection
    {
        $router = $this->app->make('router');

        return collect($router->getRoutes())
            ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/'))
            ->mapWithKeys(fn (Route $route) => [
                $route->getName() => [
                    'methods' => array_values(array_diff($route->methods(), ['HEAD'])),
                    'uri' => $route->uri(),
                    'middleware' => $router->resolveMiddleware($route->gatherMiddleware()),
                ],
            ])
            ->sortKeys();
    }

    public function test_the_api_routes_are_the_ones_the_application_registers(): void
    {
        // The expected middleware below is the effective runtime order, the
        // one the priority rules in back/bootstrap/app.php produce.
        $expected = [
            'auth.login' => [
                'methods' => ['POST'],
                'uri' => 'api/auth/login',
                'middleware' => [
                    'App\\Http\\Middleware\\ThrottleFirstPartyRequests:login_rate_limit,ip_email',
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'auth.logout' => [
                'methods' => ['POST'],
                'uri' => 'api/auth/logout',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'auth.me' => [
                'methods' => ['GET'],
                'uri' => 'api/auth/me',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'demo-data.store' => [
                'methods' => ['POST'],
                'uri' => 'api/demo-data',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.csrf-cookie' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/csrf-cookie',
                'middleware' => [
                    'App\\Http\\Middleware\\ThrottleFirstPartyRequests',
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.errors.index' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/errors',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.errors.show' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/errors/{id}',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.errors.status' => [
                'methods' => ['PATCH'],
                'uri' => 'api/glitchvy/errors/{id}/status',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.errors.store' => [
                'methods' => ['POST'],
                'uri' => 'api/glitchvy/errors',
                'middleware' => [
                    'App\\Http\\Middleware\\AuthenticateProjectApiKey',
                    'Illuminate\\Routing\\Middleware\\ThrottleRequests:glitchvy-ingest',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.issues.index' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/issues',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.issues.show' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/issues/{id}',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.issues.status' => [
                'methods' => ['PATCH'],
                'uri' => 'api/glitchvy/issues/{id}/status',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.screenshot.show' => [
                'methods' => ['GET'],
                'uri' => 'api/glitchvy/errors/{id}/screenshot',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'glitchvy.screenshot.upload' => [
                'methods' => ['POST'],
                'uri' => 'api/glitchvy/errors/{id}/screenshot',
                'middleware' => [
                    'App\\Http\\Middleware\\AuthenticateProjectApiKey',
                    'Illuminate\\Routing\\Middleware\\ThrottleRequests:glitchvy-ingest',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'projects.api-keys.index' => [
                'methods' => ['GET'],
                'uri' => 'api/projects/{id}/api-keys',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'projects.api-keys.store' => [
                'methods' => ['POST'],
                'uri' => 'api/projects/{id}/api-keys',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'projects.index' => [
                'methods' => ['GET'],
                'uri' => 'api/projects',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
            'projects.store' => [
                'methods' => ['POST'],
                'uri' => 'api/projects',
                'middleware' => [
                    'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful',
                    'Illuminate\\Auth\\Middleware\\Authenticate:sanctum',
                    'Illuminate\\Routing\\Middleware\\SubstituteBindings',
                ],
            ],
        ];

        $this->assertSame($expected, $this->apiRoutes()->all());
    }

    public function test_every_api_route_has_a_name(): void
    {
        foreach ($this->app->make('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                $this->assertNotNull($route->getName(), 'The API route '.$route->uri().' has no name');
            }
        }
    }
}
