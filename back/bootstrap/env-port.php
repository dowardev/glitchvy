<?php

/*
|--------------------------------------------------------------------------
| The resolution of the development ports
|--------------------------------------------------------------------------
|
| The model (GitHub issue #62): one file per mode decides the port, the
| shell overrides the file for one run, and every part of the tooling (the
| dev server, the proxy, the stop script and the documentation) resolves
| the port through this same model, so the proxy can never point at a
| different backend port than the one the server is actually using.
|
| The chain of the backend, from the strongest source to the weakest:
|
|   1. the explicit `--port` option of `artisan serve`
|   2. BACK_PORT in the shell
|   3. SERVER_PORT exported in the environment
|   4. SERVER_PORT in the env file of the mode (back/.env.<mode>)
|   5. SERVER_PORT in the generic env file (back/.env)
|   6. 8000, the default of Laravel
|
| The chain of the frontend, resolved here too because the allowlists of
| the API have to name the origin the SPA really serves:
|
|   1. FRONT_PORT in the shell
|   2. FRONT_PORT in the env file of the mode (front/.env.<mode>)
|   3. 8100, the default of Ionic
|
| This file runs BEFORE Laravel loads the env files (it is required at the
| top of bootstrap/app.php), so the resolved values are already in the
| environment when Dotenv reads the files: the repository of Laravel is
| immutable, so it never overwrites a variable that is already there.
|
*/

require_once __DIR__.'/env-shell.php';

if (! function_exists('glitchvy_env_port_valid')) {
    /**
     * Whether a value is a port: a number between 1 and 65535.
     */
    function glitchvy_env_port_valid(?string $value): bool
    {
        if ($value === null || ! preg_match('/^\d+$/', $value)) {
            return false;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535;
    }

    /**
     * The `--port` option of the command line, when the command has one.
     *
     * @param  array<int, string>  $argv
     */
    function glitchvy_env_port_option(array $argv): ?string
    {
        foreach ($argv as $index => $argument) {
            if ($argument === '--port' && isset($argv[$index + 1])) {
                return trim($argv[$index + 1]);
            }

            if (str_starts_with($argument, '--port=')) {
                return trim(substr($argument, 7));
            }
        }

        return null;
    }

    /**
     * The command of the console: the first argument that is not an option
     * and not the value of an option.
     *
     * @param  array<int, string>  $argv
     */
    function glitchvy_env_command(array $argv): ?string
    {
        // The global option that takes its value in the next argument.
        $optionsWithValue = ['--env'];

        for ($index = 1; isset($argv[$index]); $index++) {
            $argument = $argv[$index];

            if ($argument === '--') {
                return $argv[$index + 1] ?? null;
            }

            if (! str_starts_with($argument, '-')) {
                return $argument;
            }

            if (in_array($argument, $optionsWithValue, true) && isset($argv[$index + 1])) {
                $index++;
            }
        }

        return null;
    }

    /**
     * The resolution of a port: the port, the source that decided it, the
     * origin that the report names, the declarations that were rejected on
     * the way, and the declaration that decided the port.
     *
     * The declaration that decided the port is what the option of the
     * command line displaces when it wins: the report has to name it, so a
     * developer that declared a port knows that the command line won.
     *
     * @param  array<int, array{name: string, value: string|null, source: string, origin: string, label?: string}>  $candidates
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, declared: array{name: string, value: string, file: string}|null}
     */
    function glitchvy_env_resolve_port(array $candidates, int $default, string $defaultOrigin): array
    {
        $rejected = [];

        foreach ($candidates as $candidate) {
            $value = $candidate['value'];

            if ($value === null || trim($value) === '') {
                continue;
            }

            if (glitchvy_env_port_valid(trim($value))) {
                return [
                    'port' => (int) trim($value),
                    'source' => $candidate['source'],
                    'origin' => $candidate['origin'],
                    'rejected' => $rejected,
                    'declared' => [
                        'name' => $candidate['name'],
                        'value' => $value,
                        'file' => $candidate['label'] ?? $candidate['origin'],
                    ],
                ];
            }

            $rejected[] = [
                'name' => $candidate['name'],
                'value' => $value,
                'file' => $candidate['label'] ?? $candidate['origin'],
                'reason' => 'it is not a port',
            ];
        }

        return [
            'port' => $default,
            'source' => 'default',
            'origin' => $defaultOrigin,
            'rejected' => $rejected,
            'declared' => null,
        ];
    }

    /**
     * The port of the backend.
     *
     * The context exists for the tests: it points the resolution at a
     * directory of fixtures instead of the env files of the machine, so
     * the chain can be checked without depending on the files the
     * developer has.
     *
     * @param  array{backDir?: string, mode?: string, argv?: array<int, string>}  $context
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, notices: array<int, string>}
     */
    function glitchvy_backend_port(array $context = []): array
    {
        $backDir = $context['backDir'] ?? dirname(__DIR__);
        $mode = $context['mode'] ?? glitchvy_env_mode($backDir);
        $modeFile = glitchvy_env_mode_file($backDir, $mode);
        $genericFile = $backDir.'/.env';

        $argv = $context['argv'] ?? ($_SERVER['argv'] ?? []);
        $argv = is_array($argv) ? $argv : [];

        $option = glitchvy_env_command($argv) === 'serve' ? glitchvy_env_port_option($argv) : null;

        $modeDeclarations = glitchvy_env_read_declarations($modeFile);
        $genericDeclarations = glitchvy_env_read_declarations($genericFile);

        $candidates = [
            [
                'name' => 'BACK_PORT',
                'value' => glitchvy_env_shell_value('BACK_PORT'),
                'source' => 'shell',
                'origin' => 'BACK_PORT in the shell',
                'label' => 'the shell',
            ],
            [
                'name' => 'SERVER_PORT',
                'value' => glitchvy_env_shell_value('SERVER_PORT'),
                'source' => 'shell',
                'origin' => 'SERVER_PORT in the environment',
                'label' => 'the shell',
            ],
            [
                'name' => 'SERVER_PORT',
                'value' => $modeDeclarations['SERVER_PORT'] ?? null,
                'source' => 'mode-file',
                'origin' => glitchvy_env_label($modeFile),
                'label' => glitchvy_env_label($modeFile),
            ],
            [
                'name' => 'SERVER_PORT',
                'value' => $genericDeclarations['SERVER_PORT'] ?? null,
                'source' => 'generic-file',
                'origin' => glitchvy_env_label($genericFile),
                'label' => glitchvy_env_label($genericFile),
            ],
        ];

        // The model without the option of the command line: the port that
        // the other side of the monorepo resolves on its own.
        $model = glitchvy_env_resolve_port($candidates, 8000, 'the default of Laravel');

        $resolution = $model;
        $notices = [];

        if ($option !== null) {
            if (glitchvy_env_port_valid($option)) {
                if ($model['port'] === (int) $option && $model['declared'] !== null) {
                    // The option agrees with the declaration: it displaces
                    // nothing, and the declaration keeps the origin of the
                    // port. The equality with the port alone is not enough:
                    // an option that only equals the default declares
                    // nothing, so it names itself as the origin.
                    $resolution = $model;
                } else {
                    $resolution = [
                        'port' => (int) $option,
                        'source' => 'option',
                        'origin' => 'the --port option of the command line',
                        'rejected' => $model['rejected'],
                        'declared' => null,
                    ];

                    if ($model['declared'] !== null) {
                        // The declaration that the option displaces is
                        // reported: the option lives in the command of this
                        // server only, so a developer that declared a port
                        // has to know that the command line won.
                        $resolution['rejected'][] = [
                            'name' => $model['declared']['name'],
                            'value' => $model['declared']['value'],
                            'file' => $model['declared']['file'],
                            'reason' => 'the --port option of the command line ('.$option.') decides the port',
                        ];
                    }

                    // The option of the command line lives in the command
                    // of this server only: the frontend cannot see it, so
                    // the proxy of the dev server would keep the port of
                    // the model. The dev server follows the port that
                    // this server publishes, and the shell keeps the
                    // proxy on the same port when the publication is not
                    // there.
                    $notices[] = 'the --port option of the command line ('.$option.') decides the port of the server: the dev server follows the port that this server publishes, and BACK_PORT='.$option.' keeps the proxy of the dev server on the same port when the publication is not there.';
                }
            } else {
                // An invalid option decides nothing: the model decides the
                // port, and the invalid option is reported.
                $resolution['rejected'][] = [
                    'name' => '--port',
                    'value' => $option,
                    'file' => 'the command line',
                    'reason' => 'it is not a port',
                ];
            }
        }

        // The local variants never decide a port: a declaration there is
        // reported as ignored, never applied silently.
        $resolution['rejected'] = array_merge(
            $resolution['rejected'],
            glitchvy_env_ignored_declarations(
                glitchvy_env_ignored_files($backDir, $mode),
                'SERVER_PORT',
                'the port is declared in '.glitchvy_env_label($modeFile),
            ),
        );

        $resolution['notices'] = $notices;

        return $resolution;
    }

    /**
     * The port of the frontend, resolved from the backend so the allowlists
     * of the API can name the origin the SPA really serves.
     *
     * The publication of the dev server (bootstrap/env-runtime.php) names
     * the port it really took: it is an observed value, so it beats the
     * declared ones. The context carries it, so the resolution stays pure
     * and the tests can point it at a fixture.
     *
     * @param  array{frontDir?: string, mode?: string, published?: array{port: int, host: string, pid: int}|null}  $context
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, notices: array<int, string>}
     */
    function glitchvy_frontend_port(array $context = []): array
    {
        $frontDir = $context['frontDir'] ?? dirname(__DIR__, 2).'/front';
        $mode = $context['mode'] ?? glitchvy_env_mode(dirname(__DIR__));
        $modeFile = glitchvy_env_mode_file($frontDir, $mode);

        $modeDeclarations = glitchvy_env_read_declarations($modeFile);

        $published = $context['published'] ?? null;

        if ($published !== null) {
            $resolution = [
                'port' => (int) $published['port'],
                'source' => 'published-frontend',
                'origin' => 'the port that the running dev server published',
                'rejected' => [],
            ];
        } else {
            $resolution = glitchvy_env_resolve_port([
                [
                    'name' => 'FRONT_PORT',
                    'value' => glitchvy_env_shell_value('FRONT_PORT'),
                    'source' => 'shell',
                    'origin' => 'FRONT_PORT in the shell',
                    'label' => 'the shell',
                ],
                [
                    'name' => 'FRONT_PORT',
                    'value' => $modeDeclarations['FRONT_PORT'] ?? null,
                    'source' => 'mode-file',
                    'origin' => glitchvy_env_label($modeFile),
                    'label' => glitchvy_env_label($modeFile),
                ],
            ], 8100, 'the default of Ionic');
        }

        // The generic file and the local variants of the frontend never
        // decide the port.
        $ignoredFiles = array_merge(
            [
                ['label' => 'the generic file', 'file' => $frontDir.'/.env'],
            ],
            glitchvy_env_ignored_files($frontDir, $mode),
        );

        $resolution['rejected'] = array_merge(
            $resolution['rejected'],
            glitchvy_env_ignored_declarations(
                $ignoredFiles,
                'FRONT_PORT',
                'the port is declared in '.glitchvy_env_label($modeFile),
            ),
        );

        $resolution['notices'] = [];

        return $resolution;
    }

    /**
     * The origin of the frontend: the one a developer declared, or the one
     * of the resolved frontend port.
     *
     * @return array{url: string, origin: string}
     */
    function glitchvy_env_frontend_url(array $front, array $context = []): array
    {
        $backDir = $context['backDir'] ?? dirname(__DIR__);
        $mode = $context['mode'] ?? glitchvy_env_mode($backDir);

        $candidates = [
            [
                'name' => 'FRONTEND_URL',
                'value' => glitchvy_env_shell_value('FRONTEND_URL'),
                'source' => 'shell',
                'origin' => 'FRONTEND_URL in the shell',
            ],
        ];

        foreach ([
            glitchvy_env_mode_file($backDir, $mode),
            $backDir.'/.env',
        ] as $file) {
            $declarations = glitchvy_env_read_declarations($file);

            if (! isset($declarations['FRONTEND_URL'])) {
                continue;
            }

            $candidates[] = [
                'name' => 'FRONTEND_URL',
                'value' => $declarations['FRONTEND_URL'],
                'source' => 'mode-file',
                'origin' => glitchvy_env_label($file),
            ];
        }

        $declared = null;
        $origin = 'the resolved frontend port';

        foreach ($candidates as $candidate) {
            $value = $candidate['value'];

            if (is_string($value) && trim($value) !== '') {
                $declared = trim($value);
                $origin = $candidate['origin'];
                break;
            }
        }

        if ($declared === null) {
            return [
                'url' => 'http://localhost:'.$front['port'],
                'origin' => 'the resolved frontend port',
            ];
        }

        $parts = parse_url($declared);
        $host = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;

        // A loopback origin names a port of the development: that port
        // follows the model, so the allowlist of the API names the origin
        // the SPA really serves. An origin of a host (a deployment) keeps
        // the port it declares.
        if ($port !== null && in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            return [
                'url' => ($parts['scheme'] ?? 'http').'://'.$host.':'.$front['port'],
                'origin' => $origin.', with the resolved frontend port',
            ];
        }

        return ['url' => $declared, 'origin' => $origin];
    }

    /**
     * Publish a value in the environment, so Laravel reads it.
     *
     * The repository of Laravel is immutable: a variable that is already in
     * the environment survives the load of the env files.
     */
    function glitchvy_env_publish(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * The lines of the report of the resolution.
     *
     * @return array<int, string>
     */
    function glitchvy_env_port_report(array $back, array $front, array $frontendUrl): array
    {
        $lines = [
            'backend-port: the backend port is '.$back['port'].' (origin: '.$back['origin'].').',
            'frontend-port: the frontend port is '.$front['port'].' (origin: '.$front['origin'].').',
            'backend-frontend-url: the origin of the frontend is '.$frontendUrl['url'].' (origin: '.$frontendUrl['origin'].').',
        ];

        foreach (array_merge($back['rejected'], $front['rejected']) as $entry) {
            $lines[] = 'dev-port: the declaration of '.$entry['name'].' in '.$entry['file'].' ("'.$entry['value'].'") is ignored: '.$entry['reason'].'.';
        }

        foreach (array_merge($back['notices'] ?? [], $front['notices'] ?? []) as $notice) {
            $lines[] = 'dev-port: '.$notice;
        }

        return $lines;
    }

    /**
     * Resolve the ports and publish them, before Laravel loads the env
     * files.
     *
     * SERVER_PORT is the variable that `artisan serve` reads, so the
     * server listens on the resolved port, and it fails loudly when that
     * port is taken instead of moving silently to the next one.
     */
    function glitchvy_apply_env_port(): void
    {
        // The publication of the dev server: the port it really took. It
        // is alive only while that server runs.
        $published = glitchvy_runtime_frontend_publication();

        $back = glitchvy_backend_port();
        $front = glitchvy_frontend_port(['published' => $published]);
        $frontendUrl = glitchvy_env_frontend_url($front);

        glitchvy_env_publish('SERVER_PORT', (string) $back['port']);
        glitchvy_env_publish('FRONTEND_URL', $frontendUrl['url']);

        $argv = $_SERVER['argv'] ?? [];

        if (is_array($argv) && glitchvy_env_command($argv) === 'serve') {
            // The publication of this server: the mode and the port that
            // it really uses, so the dev server follows them even when
            // the command line named a mode or a port that the files do
            // not.
            glitchvy_runtime_publish_backend(glitchvy_env_mode(), (int) $back['port']);

            foreach (glitchvy_env_port_report($back, $front, $frontendUrl) as $line) {
                fwrite(STDOUT, $line.PHP_EOL);
            }
        }
    }
}
