<?php

/*
|--------------------------------------------------------------------------
| The mode of the backend and the env files that belong to it
|--------------------------------------------------------------------------
|
| The model of the development ports (GitHub issue #62): one file per mode
| decides the port. This file resolves the mode and reads the declarations
| of the env files, the same way the frontend does (front/config/envMode.ts
| and front/config/devPorts.ts), so both sides of the monorepo speak the
| same language about the files.
|
| The mode comes from the `--env` option of the console, then from an
| exported APP_ENV, then from the APP_ENV of the generic env file (the
| file that Laravel always loads, so it names the mode the API really
| runs in), and the fallback is the mode of the development.
|
| `local` is NOT a mode: the local variants (.env.local and
| .env.<mode>.local) never decide a port, so they never name the file that
| decides. A mode of `local` falls back to the mode of the development,
| whose file is back/.env.development.
|
| This file only reads. It never writes an env file and it never prints a
| value that is not a port or an origin.
|
*/

if (! function_exists('glitchvy_env_mode_name')) {
    /**
     * The name of a mode, when the value names one.
     */
    function glitchvy_env_mode_name(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || strtolower($trimmed) === 'local') {
            return null;
        }

        if (! preg_match('/^[A-Za-z0-9_-]+$/', $trimmed)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * The mode the console asks for with `--env`.
     *
     * @param  array<int, string>  $argv
     */
    function glitchvy_env_mode_option(array $argv): ?string
    {
        foreach ($argv as $index => $argument) {
            if ($argument === '--env' && isset($argv[$index + 1])) {
                return glitchvy_env_mode_name($argv[$index + 1]);
            }

            if (str_starts_with($argument, '--env=')) {
                return glitchvy_env_mode_name(substr($argument, 6));
            }
        }

        return null;
    }

    /**
     * The APP_ENV that the shell exports.
     *
     * At this point Laravel has not loaded the env files yet, so the only
     * APP_ENV that exists here is the one a developer exported.
     */
    function glitchvy_env_mode_exported(): ?string
    {
        $candidates = [
            $_SERVER['APP_ENV'] ?? null,
            $_ENV['APP_ENV'] ?? null,
            getenv('APP_ENV') ?: null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return glitchvy_env_mode_name($candidate);
            }
        }

        return null;
    }

    /**
     * The APP_ENV that the generic env file declares.
     *
     * The generic file is the file that Laravel always loads, so an
     * APP_ENV declared there is the mode the API really runs in. The
     * resolver runs BEFORE Laravel loads the env files, so it reads that
     * declaration itself.
     */
    function glitchvy_env_mode_generic(string $dir): ?string
    {
        $declarations = glitchvy_env_read_declarations($dir.'/.env');

        if (! isset($declarations['APP_ENV'])) {
            return null;
        }

        return glitchvy_env_mode_name($declarations['APP_ENV']);
    }

    /**
     * The mode of the backend.
     *
     * The generic env file is the last source of the mode: the API runs
     * in the mode that file declares, so the file of the development
     * never decides the port of another mode.
     */
    function glitchvy_env_mode(?string $dir = null): string
    {
        $argv = $_SERVER['argv'] ?? [];

        return glitchvy_env_mode_option(is_array($argv) ? $argv : [])
            ?? glitchvy_env_mode_exported()
            ?? glitchvy_env_mode_generic($dir ?? dirname(__DIR__))
            ?? 'development';
    }

    /**
     * The value of a declaration, the way dotenv reads it.
     *
     * A quoted value keeps everything inside its quotes, an unquoted value
     * ends at the first `#`, and the spaces around it are trimmed.
     */
    function glitchvy_env_strip_comment(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed !== '' && ($trimmed[0] === '"' || $trimmed[0] === "'")) {
            $quote = $trimmed[0];
            $end = strpos($trimmed, $quote, 1);

            return $end === false ? $trimmed : substr($trimmed, 1, $end);
        }

        $cut = strpos($trimmed, '#');

        return trim($cut === false ? $trimmed : substr($trimmed, 0, $cut));
    }

    /**
     * The declarations of an env file, the way dotenv reads them.
     *
     * The last declaration of a name wins, like dotenv does. A file that
     * does not exist holds nothing.
     *
     * @return array<string, string>
     */
    function glitchvy_env_read_declarations(string $file): array
    {
        if (! is_file($file) || ! is_readable($file)) {
            return [];
        }

        $declarations = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (! preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $matches)) {
                continue;
            }

            $declarations[$matches[1]] = glitchvy_env_strip_comment($matches[2]);
        }

        return $declarations;
    }

    /**
     * The env file of the mode: the file that decides.
     */
    function glitchvy_env_mode_file(string $dir, string $mode): string
    {
        return $dir.'/.env.'.$mode;
    }

    /**
     * The env files of the backend that never decide a port: the local
     * variants. The generic file (.env) IS a source of lower priority (the
     * chain of the issue names it), so it is not in this list.
     *
     * @return array<int, array{label: string, file: string}>
     */
    function glitchvy_env_ignored_files(string $dir, string $mode): array
    {
        return [
            ['label' => 'the local variant', 'file' => $dir.'/.env.local'],
            ['label' => 'the local variant', 'file' => $dir.'/.env.'.$mode.'.local'],
        ];
    }

    /**
     * The declarations of a name that the given files hold: they are
     * reported as ignored, never applied silently.
     *
     * @param  array<int, array{label: string, file: string}>  $files
     * @return array<int, array{name: string, value: string, file: string, reason: string}>
     */
    function glitchvy_env_ignored_declarations(array $files, string $name, string $reason): array
    {
        $ignored = [];

        foreach ($files as $source) {
            $declarations = glitchvy_env_read_declarations($source['file']);

            if (! array_key_exists($name, $declarations)) {
                continue;
            }

            $ignored[] = [
                'name' => $name,
                'value' => $declarations[$name],
                'file' => $source['label'],
                'reason' => $reason,
            ];
        }

        return $ignored;
    }

    /**
     * The path of a file, as the report names it: relative to the root of
     * the monorepo.
     */
    function glitchvy_env_label(string $path): string
    {
        $root = dirname(__DIR__, 2);
        $relative = str_starts_with($path, $root.'/') ? substr($path, strlen($root) + 1) : $path;

        return $relative;
    }
}
