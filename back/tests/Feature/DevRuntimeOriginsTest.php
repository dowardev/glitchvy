<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Http\Middleware\RefreshDevRuntimeOrigins;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Support\Facades\Config;

/**
 * The allowlist of the API follows the dev server that really runs
 * (GitHub issue #62).
 *
 * The dev server can take a port that only its own command line names, and
 * the API cannot see that command line. The dev server publishes the port
 * it really took, and the API names that origin.
 */
class DevRuntimeOriginsTest extends \Tests\TestCase
{
    private string $runtimeDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runtimeDir = sys_get_temp_dir().'/glitchvy-runtime-feature-'.uniqid();

        mkdir($this->runtimeDir, 0o777, true);

        putenv('GLITCHVY_RUNTIME_DIR='.$this->runtimeDir);

        // The development is the environment where the allowlist follows
        // the dev server.
        $this->app->detectEnvironment(fn () => 'development');

        // Testbench replaces the global stack of the application with its
        // own default, so the stack that back/bootstrap/app.php declares
        // is restored here: the behavior of the middleware is what this
        // test exercises.
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);

        $middleware = new Middleware;

        $middleware->prepend(RefreshDevRuntimeOrigins::class);

        $kernel->setGlobalMiddleware($middleware->getGlobalMiddleware());
    }

    protected function tearDown(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR');

        $this->removeDirectory($this->runtimeDir);

        parent::tearDown();
    }

    public function test_the_middleware_runs_before_the_cors_middleware(): void
    {
        // The application of the repository is loaded apart: the suite
        // replaces the global stack of the application with its own
        // default, so the stack of the real application is the only one
        // that shows the order of the middleware.
        $app = require base_path('bootstrap/app.php');

        // The application was never booted, so its destruction asks for a
        // configuration that it never loaded.
        $app->instance('config', new \Illuminate\Config\Repository([]));

        $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);

        $property = (new \ReflectionObject($kernel))->getProperty('middleware');
        $property->setAccessible(true);

        $global = $property->getValue($kernel);

        $position = array_search(RefreshDevRuntimeOrigins::class, $global, true);
        $cors = array_search(HandleCors::class, $global, true);

        $this->assertIsInt($position);
        $this->assertIsInt($cors);
        $this->assertLessThan($cors, $position, 'The allowlist has to be refreshed before the CORS middleware reads it.');
    }

    public function test_the_origin_of_the_published_dev_server_is_allowed(): void
    {
        Config::set('cors.allowed_origins', ['http://localhost:5173', 'http://localhost:3000']);

        $this->publishFrontend(['port' => 8105, 'host' => 'localhost']);

        $response = $this->getJson('/api/glitchvy/errors', [
            'Origin' => 'http://localhost:8105',
        ]);

        $this->assertSame(
            'http://localhost:8105',
            $response->headers->get('Access-Control-Allow-Origin')
        );
    }

    public function test_without_a_publication_the_origin_is_not_allowed(): void
    {
        Config::set('cors.allowed_origins', ['http://localhost:5173', 'http://localhost:3000']);

        $response = $this->getJson('/api/glitchvy/errors', [
            'Origin' => 'http://localhost:8105',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_the_publication_of_a_dead_dev_server_decides_nothing(): void
    {
        Config::set('cors.allowed_origins', ['http://localhost:5173', 'http://localhost:3000']);

        $this->publishFrontend(['port' => 8105, 'host' => 'localhost', 'pid' => 2147483647]);

        $response = $this->getJson('/api/glitchvy/errors', [
            'Origin' => 'http://localhost:8105',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function publishFrontend(array $payload): void
    {
        file_put_contents(
            $this->runtimeDir.'/frontend.json',
            json_encode($payload + [
                'pid' => getmypid(),
                'startedAt' => gmdate('c'),
            ], JSON_UNESCAPED_SLASHES),
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;

            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}
