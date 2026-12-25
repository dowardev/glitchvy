<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-runtime.php';

/**
 * The runtime channel of the development servers (GitHub issue #62).
 *
 * The channel carries what the command line of a server decides: the mode
 * that the backend took and the port that a dev server took. The other
 * side of the monorepo cannot see those values any other way.
 *
 * The tests point the channel at a directory of fixtures, so they never
 * read the publication of a run of the machine.
 */
class DevRuntimeTest extends TestCase
{
    private string $fixtureDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureDir = sys_get_temp_dir().'/glitchvy-runtime-fixture-'.uniqid();

        mkdir($this->fixtureDir, 0o777, true);

        putenv('GLITCHVY_RUNTIME_DIR='.$this->fixtureDir.'/runtime');
    }

    protected function tearDown(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR');

        $this->removeDirectory($this->fixtureDir);

        parent::tearDown();
    }

    public function test_the_backend_publishes_the_mode_and_the_port_it_uses(): void
    {
        $file = glitchvy_runtime_publish_backend('production', 8005);

        $this->assertFileExists($file);

        $publication = glitchvy_runtime_backend_publication();

        $this->assertIsArray($publication);
        $this->assertSame('production', $publication['mode']);
        $this->assertSame(8005, $publication['port']);
        $this->assertSame(getmypid(), $publication['pid']);
    }

    public function test_the_publication_of_a_dead_process_decides_nothing(): void
    {
        glitchvy_runtime_write($this->runtimeFile('backend.json'), [
            'mode' => 'development',
            'port' => 8005,
            'pid' => 2147483647,
            'startedAt' => '2026-12-07T00:00:00+00:00',
        ]);

        $this->assertNull(glitchvy_runtime_backend_publication());
    }

    public function test_a_publication_without_a_valid_port_decides_nothing(): void
    {
        glitchvy_runtime_write($this->runtimeFile('backend.json'), [
            'mode' => 'development',
            'port' => 0,
            'pid' => getmypid(),
        ]);

        $this->assertNull(glitchvy_runtime_backend_publication());
    }

    public function test_a_publication_without_a_mode_decides_nothing(): void
    {
        glitchvy_runtime_write($this->runtimeFile('backend.json'), [
            'port' => 8005,
            'pid' => getmypid(),
        ]);

        $this->assertNull(glitchvy_runtime_backend_publication());
    }

    public function test_the_frontend_publication_names_the_port_it_took(): void
    {
        glitchvy_runtime_write($this->runtimeFile('frontend.json'), [
            'port' => 8105,
            'host' => 'localhost',
            'pid' => getmypid(),
        ]);

        $publication = glitchvy_runtime_frontend_publication();

        $this->assertIsArray($publication);
        $this->assertSame(8105, $publication['port']);
        $this->assertSame('localhost', $publication['host']);
    }

    public function test_the_origins_of_the_published_frontend_name_the_port(): void
    {
        glitchvy_runtime_write($this->runtimeFile('frontend.json'), [
            'port' => 8105,
            'host' => 'localhost',
            'pid' => getmypid(),
        ]);

        $origins = glitchvy_runtime_frontend_origins();

        // A loopback host names the two origins of the development: the
        // one the browser uses and the one of the numeric address.
        $this->assertSame([
            'http://localhost:8105',
            'http://127.0.0.1:8105',
        ], $origins);
    }

    public function test_without_a_publication_there_are_no_origins(): void
    {
        $this->assertSame([], glitchvy_runtime_frontend_origins());
    }

    public function test_the_shell_moves_the_directory_of_the_channel(): void
    {
        $this->assertSame(
            $this->fixtureDir.'/runtime',
            glitchvy_runtime_dir(),
        );

        putenv('GLITCHVY_RUNTIME_DIR='.$this->fixtureDir.'/other');

        $this->assertSame(
            $this->fixtureDir.'/other',
            glitchvy_runtime_dir(),
        );
    }

    private function runtimeFile(string $name): string
    {
        return $this->fixtureDir.'/runtime/'.$name;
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
