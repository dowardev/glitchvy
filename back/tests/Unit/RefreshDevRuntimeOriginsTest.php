<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Unit;

use App\Http\Middleware\RefreshDevRuntimeOrigins;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-runtime.php';

/**
 * The allowlist of the API follows the dev server that really runs
 * (GitHub issue #62).
 *
 * The dev server can take a port that only its own command line names, and
 * the API cannot see that command line. The dev server publishes the port
 * it really took, and the API names that origin.
 */
class RefreshDevRuntimeOriginsTest extends TestCase
{
    private string $runtimeDir;

    private Repository $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runtimeDir = sys_get_temp_dir().'/glitchvy-origins-fixture-'.uniqid();

        mkdir($this->runtimeDir, 0o777, true);

        putenv('GLITCHVY_RUNTIME_DIR='.$this->runtimeDir);

        $this->config = new Repository([
            'cors' => ['allowed_origins' => ['http://localhost:5173']],
        ]);
    }

    protected function tearDown(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR');

        $this->removeDirectory($this->runtimeDir);

        parent::tearDown();
    }

    public function test_the_origin_of_the_published_dev_server_joins_the_allowlist(): void
    {
        $this->publishFrontend(['port' => 8105, 'host' => 'localhost']);

        $this->handle('development');

        $this->assertSame([
            'http://localhost:5173',
            'http://localhost:8105',
            'http://127.0.0.1:8105',
        ], $this->config->get('cors.allowed_origins'));
    }

    public function test_without_a_publication_the_allowlist_does_not_change(): void
    {
        $this->handle('development');

        $this->assertSame(['http://localhost:5173'], $this->config->get('cors.allowed_origins'));
    }

    public function test_the_publication_of_a_dead_dev_server_decides_nothing(): void
    {
        $this->publishFrontend(['port' => 8105, 'host' => 'localhost', 'pid' => 2147483647]);

        $this->handle('development');

        $this->assertSame(['http://localhost:5173'], $this->config->get('cors.allowed_origins'));
    }

    public function test_outside_the_development_the_allowlist_does_not_change(): void
    {
        $this->publishFrontend(['port' => 8105, 'host' => 'localhost']);

        $this->handle('production');

        $this->assertSame(['http://localhost:5173'], $this->config->get('cors.allowed_origins'));
    }

    public function test_the_wildcard_of_the_default_stays_alone(): void
    {
        $this->config->set('cors.allowed_origins', ['*']);

        $this->publishFrontend(['port' => 8105, 'host' => 'localhost']);

        $this->handle('development');

        $this->assertSame(['*'], $this->config->get('cors.allowed_origins'));
    }

    public function test_the_request_reaches_the_next_middleware(): void
    {
        $reached = false;

        $this->handle('development', function () use (&$reached) {
            $reached = true;

            return 'ok';
        });

        $this->assertTrue($reached);
    }

    private function handle(string $environment, ?callable $next = null): mixed
    {
        $middleware = new RefreshDevRuntimeOrigins($this->config, $environment);

        return $middleware->handle(Request::create('/api/glitchvy/errors'), $next ?? fn () => 'ok');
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
