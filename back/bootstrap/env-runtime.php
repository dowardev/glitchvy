<?php

/*
|--------------------------------------------------------------------------
| The runtime channel of the development servers
|--------------------------------------------------------------------------
|
| The model (GitHub issue #62) resolves the ports from the env files of the
| mode and from the shell. Two values live outside of them: the mode that
| the backend takes from the `--env` option of its own command line, and
| the port that a dev server takes from the `--port` option of its own
| command line. The other side of the monorepo cannot see either one, so
| the two sides can disagree about the port that a run really uses.
|
| This file is the channel that closes that gap: every server publishes the
| values it really uses in a file of the runtime directory, and the other
| side reads them. A publication is honored only while the process that
| wrote it is alive, so a file left behind by a server that died never
| decides anything.
|
| The directory is `.dev-runtime/` in the root of the monorepo, and git
| ignores it: it holds the state of a run, not a source of the model. The
| shell can move it with GLITCHVY_RUNTIME_DIR, so a test (or a second clone
| in the same machine) never reads the publication of another run.
|
| This file only writes files of the runtime directory. It never writes an
| env file, it never reads a value that is not a port or a mode, and it
| never talks to a network.
|
*/

if (! function_exists('glitchvy_runtime_shell_value')) {
    /**
     * The value of an exported variable. An empty value counts as absent.
     */
    function glitchvy_runtime_shell_value(string $name): ?string
    {
        $candidates = [
            $_SERVER[$name] ?? null,
            $_ENV[$name] ?? null,
            getenv($name) ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * The directory of the runtime.
     *
     * The shell can move it with GLITCHVY_RUNTIME_DIR: a relative path is
     * resolved against the root of the monorepo, an absolute one is taken
     * as it is.
     */
    function glitchvy_runtime_dir(array $context = []): string
    {
        $root = $context['repoRoot'] ?? dirname(__DIR__, 2);
        $override = glitchvy_runtime_shell_value('GLITCHVY_RUNTIME_DIR');

        if ($override === null) {
            return $root.'/.dev-runtime';
        }

        if (str_starts_with($override, '/')) {
            return $override;
        }

        return $root.'/'.$override;
    }

    /**
     * The path of a file of the runtime directory.
     */
    function glitchvy_runtime_file(string $name, array $context = []): string
    {
        return glitchvy_runtime_dir($context).'/'.$name;
    }

    /**
     * Whether a number is a port: a whole number between 1 and 65535.
     */
    function glitchvy_runtime_port_valid(mixed $value): bool
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^\d+$/', $value))) {
            return false;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535;
    }

    /**
     * Whether a process is alive.
     *
     * A process of another user reports EPERM instead of a clean answer:
     * the process exists, so the publication is alive too.
     */
    function glitchvy_runtime_process_alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (function_exists('posix_kill')) {
            if (@posix_kill($pid, 0)) {
                return true;
            }

            // EPERM (1): the process exists, it just belongs to another
            // user. Any other error means that it is gone.
            return posix_get_last_error() === 1;
        }

        return is_dir('/proc/'.$pid);
    }

    /**
     * Writes a publication.
     *
     * The write goes to a temporary file that is renamed over the target,
     * so a reader never sees a half written file.
     *
     * @param  array<string, mixed>  $payload
     */
    function glitchvy_runtime_write(string $file, array $payload): void
    {
        $directory = dirname($file);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $temporary = $file.'.'.getmypid().'.tmp';

        file_put_contents(
            $temporary,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
        );

        rename($temporary, $file);
    }

    /**
     * Removes a publication.
     */
    function glitchvy_runtime_remove(string $file): void
    {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Reads a publication without validating it.
     *
     * @return array<string, mixed>|null
     */
    function glitchvy_runtime_read(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        $contents = @file_get_contents($file);

        if ($contents === false) {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Publishes the values that the backend really uses.
     *
     * The backend calls this when it starts a server: the mode comes from
     * its own command line and the port from the resolver of the backend.
     * The publication is removed when the server stops, so a run that ends
     * leaves nothing behind.
     */
    function glitchvy_runtime_publish_backend(string $mode, int $port, array $context = []): string
    {
        $file = glitchvy_runtime_file('backend.json', $context);

        glitchvy_runtime_write($file, [
            'mode' => $mode,
            'port' => $port,
            'pid' => getmypid(),
            'startedAt' => gmdate('c'),
        ]);

        register_shutdown_function(function () use ($file): void {
            $publication = glitchvy_runtime_read($file);

            if (($publication['pid'] ?? null) === getmypid()) {
                glitchvy_runtime_remove($file);
            }
        });

        return $file;
    }

    /**
     * Reads the publication of the backend, when it is alive.
     *
     * @return array{mode: string, port: int, pid: int}|null
     */
    function glitchvy_runtime_backend_publication(array $context = []): ?array
    {
        $payload = glitchvy_runtime_read(glitchvy_runtime_file('backend.json', $context));

        if ($payload === null) {
            return null;
        }

        $mode = $payload['mode'] ?? null;
        $port = $payload['port'] ?? null;
        $pid = $payload['pid'] ?? null;

        if (! is_string($mode) || $mode === '') {
            return null;
        }

        if (! glitchvy_runtime_port_valid($port)) {
            return null;
        }

        if (! is_int($pid) && ! (is_string($pid) && preg_match('/^\d+$/', $pid))) {
            return null;
        }

        $pid = (int) $pid;

        if (! glitchvy_runtime_process_alive($pid)) {
            return null;
        }

        return ['mode' => $mode, 'port' => (int) $port, 'pid' => $pid];
    }

    /**
     * Reads the publication of the frontend, when it is alive.
     *
     * @return array{port: int, host: string, pid: int}|null
     */
    function glitchvy_runtime_frontend_publication(array $context = []): ?array
    {
        $payload = glitchvy_runtime_read(glitchvy_runtime_file('frontend.json', $context));

        if ($payload === null) {
            return null;
        }

        $port = $payload['port'] ?? null;
        $pid = $payload['pid'] ?? null;

        if (! glitchvy_runtime_port_valid($port)) {
            return null;
        }

        if (! is_int($pid) && ! (is_string($pid) && preg_match('/^\d+$/', $pid))) {
            return null;
        }

        $pid = (int) $pid;

        if (! glitchvy_runtime_process_alive($pid)) {
            return null;
        }

        $host = $payload['host'] ?? 'localhost';

        return [
            'port' => (int) $port,
            'host' => is_string($host) && $host !== '' ? $host : 'localhost',
            'pid' => $pid,
        ];
    }

    /**
     * The origins that the published frontend serves.
     *
     * A loopback host names the two origins of the development: the one
     * the browser uses and the one of the numeric address.
     *
     * @return array<int, string>
     */
    function glitchvy_runtime_frontend_origins(array $context = []): array
    {
        $publication = glitchvy_runtime_frontend_publication($context);

        if ($publication === null) {
            return [];
        }

        $host = $publication['host'];
        $port = $publication['port'];

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0', '::'], true)) {
            return [
                'http://localhost:'.$port,
                'http://127.0.0.1:'.$port,
            ];
        }

        if (str_contains($host, ':')) {
            return ['http://['.$host.']:'.$port];
        }

        return ['http://'.$host.':'.$port];
    }
}
