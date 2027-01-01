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
| exported APP_ENV, and when nothing names it, from the type of the program
| that runs this code: a web request reads the file of the production, a
| command of the console reads the file of the development.
|
| The generic env file (back/.env) does NOT name the mode anymore
| (GitHub issue #63): the file of the mode is the file that decides, so
| the file that decides cannot be named by a file that does not decide.
| The generic file is reported as ignored, never applied silently.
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

require_once __DIR__.'/env-shell.php';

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
        $exported = glitchvy_env_shell_value('APP_ENV');

        if ($exported === null) {
            return null;
        }

        return glitchvy_env_mode_name($exported);
    }

    /**
     * The mode of the backend when nothing names it.
     *
     * The type of the program that runs this code is the last source that
     * can name the mode: PHP_SAPI says whether this is a console (cli,
     * phpdbg, cli-server) or a request of a web server. A console reads the
     * file of the development; a request reads the file of the production.
     *
     * The host does not have to declare the mode: the process that serves
     * the traffic is started by the host and not by the deploy, so it
     * inherits neither the option of the console nor an exported APP_ENV.
     */
    function glitchvy_env_mode_default(?string $sapi = null): string
    {
        $sapi = $sapi ?? PHP_SAPI;

        return in_array($sapi, ['cli', 'phpdbg', 'cli-server'], true) ? 'development' : 'production';
    }

    /**
     * The mode of the backend.
     *
     * Three sources name the mode: the option of the console, the
     * environment, and the type of the program that runs this code. The
     * generic env file does not name it anymore (issue #63): it is not a
     * source, so it cannot decide which file is.
     *
     * @param  string|null  $dir  Kept for the callers: the mode does not
     *                             depend on any file anymore.
     * @param  string|null  $sapi  The type of the program, for the callers
     *                              that resolve the mode of another context.
     */
    function glitchvy_env_mode(?string $dir = null, ?string $sapi = null): string
    {
        $argv = $_SERVER['argv'] ?? [];

        return glitchvy_env_mode_option(is_array($argv) ? $argv : [])
            ?? glitchvy_env_mode_exported()
            ?? glitchvy_env_mode_default($sapi);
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
     * The env files of the backend that never decide anything: the generic
     * file and the local variants (GitHub issue #63).
     *
     * The generic file (back/.env) is not a source anymore: the file of
     * the mode is the file that decides. The local variants
     * (back/.env.local and back/.env.<mode>.local) never decided a port
     * either (issue #62).
     *
     * @return array<int, array{label: string, file: string}>
     */
    function glitchvy_env_ignored_files(string $dir, string $mode): array
    {
        return [
            ['label' => 'the generic file ('.glitchvy_env_label($dir.'/.env').')', 'file' => $dir.'/.env'],
            ['label' => 'the local variant ('.glitchvy_env_label($dir.'/.env.local').')', 'file' => $dir.'/.env.local'],
            ['label' => 'the local variant ('.glitchvy_env_label($dir.'/.env.'.$mode.'.local').')', 'file' => $dir.'/.env.'.$mode.'.local'],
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

if (! function_exists('glitchvy_env_ignored_env_declarations')) {
    /**
     * The declarations of the ignored files that the file of the mode does
     * not decide: those are the ones that would have applied if an
     * ignored file were a source.
     *
     * A name that the file of the mode declares with the same value is not
     * reported: nothing changed. A name that the file of the mode
     * declares with another value is reported, and a name that it does
     * not declare is reported too.
     *
     * The value of an ignored declaration is never part of the report: a
     * declaration can hold a secret, and a report that prints it writes
     * that secret in a log.
     *
     * @param  array<int, array{label: string, file: string}>  $files
     * @param  array<string, string>  $modeDeclarations
     * @return array<int, array{name: string, file: string, reason: string}>
     */
    function glitchvy_env_ignored_env_declarations(array $files, array $modeDeclarations, string $modeFile): array
    {
        $ignored = [];
        $label = glitchvy_env_label($modeFile);

        foreach ($files as $source) {
            $declarations = glitchvy_env_read_declarations($source['file']);

            foreach ($declarations as $name => $value) {
                if (! array_key_exists($name, $modeDeclarations)) {
                    $ignored[] = [
                        'name' => $name,
                        'file' => $source['label'],
                        'reason' => 'the file of the mode ('.$label.') does not declare it',
                    ];

                    continue;
                }

                if ($modeDeclarations[$name] === $value) {
                    continue;
                }

                $ignored[] = [
                    'name' => $name,
                    'file' => $source['label'],
                    'reason' => 'the file of the mode ('.$label.') declares it with another value',
                ];
            }
        }

        return $ignored;
    }

    /**
     * The lines of the report of the declarations that the ignored files
     * hold.
     *
     * @return array<int, string>
     */
    function glitchvy_env_ignored_report(string $dir, string $mode): array
    {
        $modeFile = glitchvy_env_mode_file($dir, $mode);
        $modeDeclarations = glitchvy_env_read_declarations($modeFile);

        $lines = [];

        foreach (glitchvy_env_ignored_env_declarations(
            glitchvy_env_ignored_files($dir, $mode),
            $modeDeclarations,
            $modeFile
        ) as $entry) {
            $lines[] = 'env-file: the declaration of '.$entry['name'].' in '.$entry['file'].' is ignored: '.$entry['reason'].'.';
        }

        return $lines;
    }
}

if (! function_exists('glitchvy_env_mode_file_notice')) {
    /**
     * The notice of a file of the mode that does not exist.
     *
     * The application reads no env file in that case: the generic file
     * does not decide anymore (issue #63), so a missing file of the mode
     * has to be said out loud, with the file that is missing.
     */
    function glitchvy_env_mode_file_notice(string $dir, string $mode): ?string
    {
        $modeFile = glitchvy_env_mode_file($dir, $mode);

        if (is_file($modeFile)) {
            return null;
        }

        return 'env-file: the file of the mode ('.glitchvy_env_label($modeFile).') does not exist: the application reads no env file, because the generic file does not decide anymore.';
    }
}

if (! function_exists('glitchvy_env_force_mode_file')) {
    /**
     * The file of the mode is the file that the application reads.
     *
     * Laravel loads the generic env file when nothing says otherwise, so
     * the application would read a file that does not decide (issue #63).
     * The file of the mode is named here, before the framework loads any
     * env file, and the environment of the application is published as the
     * mode, so the environment and the file agree.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     */
    function glitchvy_env_force_mode_file($app): void
    {
        $mode = glitchvy_env_mode();

        glitchvy_env_publish('APP_ENV', $mode);

        $app->loadEnvironmentFrom('.env.'.$mode);
    }
}
