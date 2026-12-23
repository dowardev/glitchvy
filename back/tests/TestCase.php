<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests;

use App\Console\Commands\BackfillIssuesCommand;
use App\Console\Commands\CreateApiKeyCommand;
use App\Console\Commands\CreateProjectCommand;
use App\Console\Commands\PruneErrorsCommand;
use App\Console\Commands\SeedDemoDataCommand;
use App\Providers\GlitchvyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Register commands manually
        $this->app->make('Illuminate\Contracts\Console\Kernel')->addCommands([
            PruneErrorsCommand::class,
            CreateProjectCommand::class,
            CreateApiKeyCommand::class,
            BackfillIssuesCommand::class,
            SeedDemoDataCommand::class,
        ]);
    }

    /**
     * Use the application bootstrap (back/bootstrap/app.php) so the suite
     * exercises the real routes, the real middleware aliases and the real
     * configuration instead of a copy of them.
     */
    protected function getApplicationBasePath(): string
    {
        return dirname(__DIR__);
    }

    /**
     * The routes are registered by the application bootstrap
     * (withRouting(api: routes/api.php)). This method stays empty on
     * purpose: declaring the routes again here would hide the real ones
     * and the suite would no longer detect a divergence.
     */
    protected function defineRoutes($router): void
    {
        // Intentionally empty.
    }

    /**
     * Find a cookie by name in a response.
     */
    protected function cookieNamed(\Illuminate\Testing\TestResponse $response, string $name): ?\Symfony\Component\HttpFoundation\Cookie
    {
        return collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === $name);
    }

    protected function getPackageProviders($app)
    {
        return [
            GlitchvyServiceProvider::class,
            \Laravel\Sanctum\SanctumServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
    }
};
