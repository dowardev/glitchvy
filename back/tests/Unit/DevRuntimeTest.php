<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Unit;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-runtime.php';
require_once __DIR__.'/../../bootstrap/env-mode.php';
require_once __DIR__.'/../../bootstrap/env-port.php';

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

    /** @var array<string, mixed> */
    private array $server;

    /** @var array<string, mixed> */
    private array $env;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureDir = sys_get_temp_dir().'/glitchvy-runtime-fixture-'.uniqid();

        mkdir($this->fixtureDir, 0o777, true);

        putenv('GLITCHVY_RUNTIME_DIR='.$this->fixtureDir.'/runtime');

        $this->server = $_SERVER;
        $this->env = $_ENV;
    }

    protected function tearDown(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR');
        putenv('APP_ENV');

        $_SERVER = $this->server;
        $_ENV = $this->env;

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

    public function test_the_capture_of_a_running_server_is_honored(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR='.$this->captureDirectory('live'));

        $publication = glitchvy_runtime_backend_publication();

        $this->assertIsArray($publication);
        $this->assertSame('development', $publication['mode']);
        $this->assertSame(8321, $publication['port']);
    }

    public function test_the_capture_of_a_dead_server_decides_nothing(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR='.$this->captureDirectory('stale'));

        $this->assertNull(glitchvy_runtime_backend_publication());
    }

    public function test_the_invalid_captures_decide_nothing(): void
    {
        foreach (['invalid-port', 'without-mode'] as $capture) {
            putenv('GLITCHVY_RUNTIME_DIR='.$this->captureDirectory($capture));

            $this->assertNull(glitchvy_runtime_backend_publication());
        }
    }

    public function test_the_captures_have_the_shape_that_the_backend_publishes(): void
    {
        $file = glitchvy_runtime_publish_backend('development', 8321);

        $published = json_decode((string) file_get_contents($file), true);

        $this->assertIsArray($published);

        // The captures stand for what the writer publishes, so they carry
        // the same fields and with the same types. A capture that drifts
        // away from the writer is a second protocol.
        foreach (['live', 'stale'] as $capture) {
            $this->assertSameShape($published, $this->capture($capture), 'the capture '.$capture);
        }
    }

    public function test_a_capture_with_the_fields_in_another_order_is_the_same_publication(): void
    {
        $file = glitchvy_runtime_publish_backend('development', 8321);

        $published = json_decode((string) file_get_contents($file), true);

        $this->assertIsArray($published);

        // The order of the fields is not part of the protocol: a capture
        // that carries them in another order is the same publication.
        $this->assertSameShape(
            $published,
            array_reverse($published, true),
            'the capture with the fields in another order',
        );
    }

    public function test_a_capture_that_loses_a_field_is_not_the_same_publication(): void
    {
        $file = glitchvy_runtime_publish_backend('development', 8321);

        $published = json_decode((string) file_get_contents($file), true);

        $this->assertIsArray($published);

        $without = $published;
        unset($without['startedAt']);

        $this->expectException(ExpectationFailedException::class);

        $this->assertSameShape($published, $without, 'the capture without a field');
    }

    public function test_the_captures_name_a_process_that_is_alive_or_a_process_that_is_gone(): void
    {
        $this->assertTrue(glitchvy_runtime_process_alive($this->capture('live')['pid']));
        $this->assertFalse(glitchvy_runtime_process_alive($this->capture('stale')['pid']));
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

    public function test_the_lookup_of_a_variable_of_the_shell_has_one_owner(): void
    {
        $this->assertTrue(function_exists('glitchvy_env_shell_value'));
        $this->assertFalse(
            function_exists('glitchvy_runtime_shell_value'),
            'the lookup of a variable of the shell has a single implementation',
        );
    }

    public function test_the_shell_value_is_read_from_the_server_array_first(): void
    {
        $_SERVER['GLITCHVY_RUNTIME_DIR'] = $this->fixtureDir.'/server';

        $this->assertSame($this->fixtureDir.'/server', glitchvy_runtime_dir());
    }

    public function test_the_shell_value_is_read_from_the_environment_array(): void
    {
        $_ENV['GLITCHVY_RUNTIME_DIR'] = $this->fixtureDir.'/environment';

        $this->assertSame($this->fixtureDir.'/environment', glitchvy_runtime_dir());
    }

    public function test_an_empty_value_of_the_shell_counts_as_absent(): void
    {
        putenv('GLITCHVY_RUNTIME_DIR=   ');

        $this->assertNull(glitchvy_env_shell_value('GLITCHVY_RUNTIME_DIR'));
    }

    public function test_the_mode_resolver_reads_a_trimmed_value_of_the_shell(): void
    {
        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);

        putenv('APP_ENV= production ');

        $this->assertSame('production', glitchvy_env_mode_exported());
    }

    public function test_the_resolver_of_the_ports_reads_the_same_value_of_the_shell(): void
    {
        unset($_SERVER['BACK_PORT'], $_ENV['BACK_PORT']);

        putenv('BACK_PORT= 9123 ');

        $resolved = glitchvy_env_resolve_port([
            [
                'name' => 'BACK_PORT',
                'value' => glitchvy_env_shell_value('BACK_PORT'),
                'source' => 'shell',
                'origin' => 'BACK_PORT in the shell',
            ],
        ], 8000, 'the default');

        $this->assertSame(9123, $resolved['port']);
        $this->assertSame('shell', $resolved['source']);
    }

    private function runtimeFile(string $name): string
    {
        return $this->fixtureDir.'/runtime/'.$name;
    }

    /**
     * Asserts that a capture carries the shape of the publication that
     * the backend writes.
     *
     * The shape is the set of the fields and the type of each one: the
     * order of the fields is not part of the protocol, so a capture that
     * carries them in another order is the same publication.
     *
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $capture
     */
    private function assertSameShape(array $published, array $capture, string $context): void
    {
        $fields = array_keys($published);
        sort($fields);

        $capturedFields = array_keys($capture);
        sort($capturedFields);

        $this->assertSame(
            $fields,
            $capturedFields,
            $context.' carries the fields that the backend publishes',
        );

        foreach ($published as $field => $value) {
            $this->assertSame(
                gettype($value),
                gettype($capture[$field]),
                'the field '.$field.' of '.$context.' has the type that the backend publishes',
            );
        }
    }

    /**
     * The directory of a capture of the channel.
     */
    private function captureDirectory(string $capture): string
    {
        return __DIR__.'/../fixtures/runtime-channel/'.$capture;
    }

    /**
     * The payload of a capture of the channel.
     *
     * @return array<string, mixed>
     */
    private function capture(string $capture): array
    {
        $contents = file_get_contents($this->captureDirectory($capture).'/backend.json');

        $this->assertIsString($contents);

        $decoded = json_decode($contents, true);

        $this->assertIsArray($decoded);

        return $decoded;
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
