<?php
// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-mode.php';
require_once __DIR__.'/../../bootstrap/env-port.php';

/**
 * The chain of the ports (GitHub issue #62).
 *
 * The tests point the resolution at a directory of fixtures instead of the
 * env files of the machine, so the chain is checked the same way on every
 * machine, with the files the test writes.
 */
class ServerPortResolverTest extends TestCase
{
    /**
     * The variables of the shell that these tests clear.
     */
    private const SHELL_VARIABLES = ['BACK_PORT', 'SERVER_PORT', 'FRONT_PORT', 'APP_ENV'];

    private string $fixtureDir;

    /**
     * The variables of the shell, as they were before the test cleared them.
     *
     * @var array<string, array{shell: string|false, env: string|null, server: string|null}>
     */
    private array $shellState = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureDir = sys_get_temp_dir().'/glitchvy-port-fixture-'.uniqid();

        mkdir($this->fixtureDir.'/back', 0o777, true);
        mkdir($this->fixtureDir.'/front', 0o777, true);

        $this->captureShell();
        $this->clearShell();
    }

    protected function tearDown(): void
    {
        $this->clearShell();
        $this->restoreShell();
        $this->removeDirectory($this->fixtureDir);

        parent::tearDown();
    }

    public function test_the_file_of_the_mode_decides_the_backend_port(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        $resolution = $this->backendPort();

        $this->assertSame(4000, $resolution['port']);
        $this->assertSame('mode-file', $resolution['source']);
    }

    public function test_the_shell_overrides_the_file_of_the_mode(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        putenv('BACK_PORT=9000');

        $resolution = $this->backendPort();

        $this->assertSame(9000, $resolution['port']);
        $this->assertSame('shell', $resolution['source']);
    }

    public function test_the_generic_file_never_decides_the_port(): void
    {
        // The generic file is not a source anymore (GitHub issue #63):
        // the file of the mode decides, and the declaration of the
        // generic file is reported as ignored, never applied silently.
        $this->writeEnv('back', '.env', "SERVER_PORT=4100\n");

        $resolution = $this->backendPort();

        $this->assertSame(8000, $resolution['port']);
        $this->assertSame('default', $resolution['source']);
        $this->assertCount(1, $resolution['rejected']);
        $this->assertSame('SERVER_PORT', $resolution['rejected'][0]['name']);
        $this->assertSame('4100', $resolution['rejected'][0]['value']);
        $this->assertStringContainsString('the generic file', $resolution['rejected'][0]['file']);
    }

    public function test_the_default_is_the_last_source(): void
    {
        $resolution = $this->backendPort();

        $this->assertSame(8000, $resolution['port']);
        $this->assertSame('default', $resolution['source']);
    }

    public function test_an_invalid_value_does_not_decide_the_port(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        putenv('BACK_PORT=not-a-port');

        $resolution = $this->backendPort();

        // The invalid declaration decides nothing: the next source of the
        // chain decides, and the invalid one is reported.
        $this->assertSame(4000, $resolution['port']);
        $this->assertSame('mode-file', $resolution['source']);
        $this->assertSame('BACK_PORT', $resolution['rejected'][0]['name']);
        $this->assertSame('it is not a port', $resolution['rejected'][0]['reason']);
    }

    public function test_the_local_variants_never_decide_the_port(): void
    {
        $this->writeEnv('back', '.env.local', "SERVER_PORT=9999\n");
        $this->writeEnv('back', '.env.development.local', "SERVER_PORT=9998\n");

        $resolution = $this->backendPort();

        $this->assertSame(8000, $resolution['port']);
        $this->assertCount(2, $resolution['rejected']);

        foreach ($resolution['rejected'] as $entry) {
            $this->assertSame('SERVER_PORT', $entry['name']);
            $this->assertStringContainsString('the port is declared in', $entry['reason']);
        }
    }

    public function test_the_option_of_the_command_line_wins_and_is_reported(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        $resolution = $this->backendPort(['artisan', 'serve', '--port=8005']);

        $this->assertSame(8005, $resolution['port']);
        $this->assertSame('option', $resolution['source']);

        // The option lives in the command of the server only: the frontend
        // cannot see it, so the report says what to export.
        $this->assertCount(1, $resolution['notices']);
        $this->assertStringContainsString('BACK_PORT=8005', $resolution['notices'][0]);
    }

    public function test_the_option_of_the_command_line_displaces_the_declaration_of_the_file(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        $resolution = $this->backendPort(['artisan', 'serve', '--port=8005']);

        $this->assertSame(8005, $resolution['port']);
        $this->assertSame('option', $resolution['source']);

        // The declaration that the option displaces is reported: the
        // option lives in the command of the server only, so a developer
        // that declared a port has to know that it did not decide.
        $this->assertCount(1, $resolution['rejected']);
        $this->assertSame('SERVER_PORT', $resolution['rejected'][0]['name']);
        $this->assertSame('4000', $resolution['rejected'][0]['value']);
        $this->assertStringContainsString(
            'the --port option of the command line (8005) decides the port',
            $resolution['rejected'][0]['reason'],
        );
    }

    public function test_the_option_of_the_command_line_displaces_the_declaration_of_the_shell(): void
    {
        putenv('BACK_PORT=4300');

        $resolution = $this->backendPort(['artisan', 'serve', '--port=8005']);

        $this->assertSame(8005, $resolution['port']);
        $this->assertCount(1, $resolution['rejected']);
        $this->assertSame('BACK_PORT', $resolution['rejected'][0]['name']);
        $this->assertSame('4300', $resolution['rejected'][0]['value']);
        $this->assertSame('the shell', $resolution['rejected'][0]['file']);
    }

    public function test_an_invalid_option_of_the_command_line_decides_nothing(): void
    {
        putenv('BACK_PORT=4300');

        $resolution = $this->backendPort(['artisan', 'serve', '--port=not-a-port']);

        $this->assertSame(4300, $resolution['port']);
        $this->assertSame('shell', $resolution['source']);

        // The invalid option is reported: it did not decide the port, and
        // a developer that wrote it has to know that.
        $this->assertCount(1, $resolution['rejected']);
        $this->assertSame('--port', $resolution['rejected'][0]['name']);
        $this->assertSame('the command line', $resolution['rejected'][0]['file']);
        $this->assertSame('it is not a port', $resolution['rejected'][0]['reason']);
    }

    public function test_the_option_that_agrees_with_the_declaration_displaces_nothing(): void
    {
        putenv('BACK_PORT=8005');

        $resolution = $this->backendPort(['artisan', 'serve', '--port=8005']);

        $this->assertSame(8005, $resolution['port']);
        $this->assertSame([], $resolution['rejected']);
    }

    public function test_the_option_of_the_command_line_names_its_own_origin_when_it_decides_alone(): void
    {
        $resolution = $this->backendPort(['artisan', 'serve', '--port=8000']);

        // Nothing is declared, so the option of the command line decides
        // the port alone: the report names it as the origin, not the
        // default that happens to hold the same number.
        $this->assertSame(8000, $resolution['port']);
        $this->assertSame('option', $resolution['source']);
        $this->assertSame('the --port option of the command line', $resolution['origin']);
        $this->assertSame([], $resolution['rejected']);
    }

    public function test_the_command_is_recognized_after_the_global_options(): void
    {
        // The command is looked for semantically, not by its position.
        $this->assertSame('serve', glitchvy_env_command(['artisan', '--env=production', 'serve', '--port=9000']));
        $this->assertSame('serve', glitchvy_env_command(['artisan', '--env', 'production', 'serve']));
        $this->assertSame('migrate', glitchvy_env_command(['artisan', '--env=production', 'migrate']));
        $this->assertNull(glitchvy_env_command(['artisan']));
    }

    public function test_the_option_of_the_command_line_wins_after_the_global_options(): void
    {
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        $resolution = $this->backendPort(['artisan', '--env=production', 'serve', '--port=9000']);

        $this->assertSame(9000, $resolution['port']);
        $this->assertSame('option', $resolution['source']);
    }

    public function test_the_file_of_the_mode_decides_the_frontend_port(): void
    {
        $this->writeEnv('front', '.env.development', "FRONT_PORT=5174\n");

        $resolution = $this->frontendPort();

        $this->assertSame(5174, $resolution['port']);
        $this->assertSame('mode-file', $resolution['source']);
    }

    public function test_the_shell_overrides_the_file_of_the_mode_of_the_frontend(): void
    {
        $this->writeEnv('front', '.env.development', "FRONT_PORT=5174\n");

        putenv('FRONT_PORT=5180');

        $resolution = $this->frontendPort();

        $this->assertSame(5180, $resolution['port']);
        $this->assertSame('shell', $resolution['source']);
    }

    public function test_the_frontend_ignores_the_generic_file_and_the_local_variants(): void
    {
        $this->writeEnv('front', '.env', "FRONT_PORT=6000\n");
        $this->writeEnv('front', '.env.local', "FRONT_PORT=6001\n");

        $resolution = $this->frontendPort();

        $this->assertSame(8100, $resolution['port']);
        $this->assertSame('default', $resolution['source']);
        $this->assertCount(2, $resolution['rejected']);
    }

    public function test_the_publication_of_the_dev_server_decides_the_frontend_port(): void
    {
        $this->writeEnv('front', '.env.development', "FRONT_PORT=5174\n");

        $resolution = glitchvy_frontend_port([
            'frontDir' => $this->fixtureDir.'/front',
            'mode' => 'development',
            'published' => ['port' => 8105, 'host' => 'localhost', 'pid' => getmypid()],
        ]);

        // The publication is an observed value: the dev server took that
        // port, so it beats the declared one.
        $this->assertSame(8105, $resolution['port']);
        $this->assertSame('published-frontend', $resolution['source']);
    }

    public function test_the_origin_of_the_frontend_follows_the_resolved_port(): void
    {
        $this->writeEnv('front', '.env.development', "FRONT_PORT=5174\n");
        $this->writeEnv('back', '.env.development', "FRONTEND_URL=http://localhost:5173\n");

        $front = $this->frontendPort();
        $url = glitchvy_env_frontend_url($front, [
            'backDir' => $this->fixtureDir.'/back',
            'mode' => 'development',
        ]);

        // The origin of the allowlist names the port the SPA really
        // serves, not the port a file declares.
        $this->assertSame('http://localhost:5174', $url['url']);
    }

    public function test_the_origin_of_a_deployment_keeps_the_port_it_declares(): void
    {
        $this->writeEnv('front', '.env.development', "FRONT_PORT=5174\n");
        $this->writeEnv('back', '.env.development', "FRONTEND_URL=https://admin.example\n");

        $front = $this->frontendPort();
        $url = glitchvy_env_frontend_url($front, [
            'backDir' => $this->fixtureDir.'/back',
            'mode' => 'development',
        ]);

        $this->assertSame('https://admin.example', $url['url']);
    }

    public function test_the_generic_file_does_not_name_the_mode(): void
    {
        // The generic file does not decide anything, so it cannot name
        // the file that decides (GitHub issue #63): the file of the
        // development decides, not the file of the production.
        $this->writeEnv('back', '.env', "APP_ENV=production\nSERVER_PORT=4100\n");
        $this->writeEnv('back', '.env.development', "SERVER_PORT=4000\n");

        $resolution = $this->backendPortInItsOwnMode();

        $this->assertSame(4000, $resolution['port']);
        $this->assertSame('mode-file', $resolution['source']);
    }

    public function test_the_mode_comes_from_the_option_of_the_command_line(): void
    {
        $argv = $_SERVER['argv'] ?? null;

        try {
            $_SERVER['argv'] = ['artisan', '--env=production', 'serve'];

            $this->assertSame('production', glitchvy_env_mode($this->fixtureDir.'/back'));
        } finally {
            if ($argv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $argv;
            }
        }
    }

    public function test_the_mode_comes_from_the_environment(): void
    {
        putenv('APP_ENV=staging');

        $this->assertSame('staging', glitchvy_env_mode($this->fixtureDir.'/back'));
    }

    public function test_the_mode_falls_back_to_the_development(): void
    {
        $this->assertSame('development', glitchvy_env_mode($this->fixtureDir.'/back'));
    }

    public function test_the_mode_falls_back_to_the_development_in_a_console(): void
    {
        $this->assertSame('development', glitchvy_env_mode($this->fixtureDir.'/back', 'cli'));
    }

    public function test_the_mode_falls_back_to_the_production_in_a_web_request(): void
    {
        // The process that serves the traffic is started by the host and not
        // by the deploy, so it names no mode: the type of the program that
        // runs it decides, and a request of a web server reads the file of
        // the production.
        $this->assertSame('production', glitchvy_env_mode($this->fixtureDir.'/back', 'litespeed'));
    }

    public function test_the_built_in_server_of_php_reads_the_file_of_the_development(): void
    {
        $this->assertSame('development', glitchvy_env_mode($this->fixtureDir.'/back', 'cli-server'));
    }

    public function test_the_environment_wins_over_the_default_of_the_web_request(): void
    {
        putenv('APP_ENV=staging');

        $this->assertSame('staging', glitchvy_env_mode($this->fixtureDir.'/back', 'litespeed'));
    }

    public function test_the_option_of_the_command_line_wins_over_the_default_of_the_web_request(): void
    {
        $argv = $_SERVER['argv'] ?? null;

        try {
            $_SERVER['argv'] = ['artisan', '--env=staging', 'serve'];

            $this->assertSame('staging', glitchvy_env_mode($this->fixtureDir.'/back', 'litespeed'));
        } finally {
            if ($argv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $argv;
            }
        }
    }

    public function test_the_presence_of_the_file_of_another_mode_does_not_select_it(): void
    {
        // The file of the production mode does not name the mode: only the
        // option of the console and the environment name it. An application
        // that finds no mode reads the file of the development mode, and
        // says that it does not exist, instead of reading the file of
        // another mode that happens to be there.
        $this->writeEnv('back', '.env.production', "APP_ENV=production\n");

        $this->assertSame('development', glitchvy_env_mode($this->fixtureDir.'/back'));

        $notice = glitchvy_env_mode_file_notice($this->fixtureDir.'/back', 'development');

        $this->assertNotNull($notice);
        $this->assertStringContainsString('.env.development', $notice);
        $this->assertStringNotContainsString('.env.production', $notice);
    }

    public function test_the_application_reads_the_file_of_the_mode(): void
    {
        // Laravel loads the generic env file when nothing says otherwise,
        // so the file of the mode is named before the framework loads any
        // env file, and the environment of the application is the mode.
        $app = new class
        {
            public ?string $file = null;

            public function loadEnvironmentFrom(string $file): void
            {
                $this->file = $file;
            }
        };

        glitchvy_env_force_mode_file($app);

        $this->assertSame('.env.development', $app->file);
        $this->assertSame('development', getenv('APP_ENV'));
        $this->assertSame('development', $_ENV['APP_ENV'] ?? null);
    }

    public function test_the_declarations_of_the_ignored_files_are_reported(): void
    {
        // The generic file and the local variants are not sources: the
        // declarations they hold are reported as ignored, so a developer
        // that moved a declaration there knows that it is not in effect.
        $this->writeEnv('back', '.env', "APP_NAME=Legacy\n");
        $this->writeEnv('back', '.env.local', "APP_NAME=Local\n");

        $lines = glitchvy_env_ignored_report($this->fixtureDir.'/back', 'development');

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('APP_NAME', $lines[0]);
        $this->assertStringContainsString('the generic file', $lines[0]);
        $this->assertStringContainsString('is ignored', $lines[0]);
        $this->assertStringContainsString('does not declare it', $lines[0]);
        $this->assertStringContainsString('the local variant', $lines[1]);

        // The value of an ignored declaration is never printed: a
        // declaration can hold a secret, and a report writes it in a log.
        $this->assertStringNotContainsString('Legacy', implode("\n", $lines));
        $this->assertStringNotContainsString('Local', implode("\n", $lines));
    }

    public function test_a_declaration_that_the_file_of_the_mode_holds_with_the_same_value_is_not_reported(): void
    {
        // Nothing changed, so there is nothing to report.
        $this->writeEnv('back', '.env', "APP_NAME=Glitchvy\n");
        $this->writeEnv('back', '.env.development', "APP_NAME=Glitchvy\n");

        $lines = glitchvy_env_ignored_report($this->fixtureDir.'/back', 'development');

        $this->assertSame([], $lines);
    }

    public function test_a_declaration_that_the_file_of_the_mode_holds_with_another_value_is_reported(): void
    {
        // The value of the ignored file is not in effect, so the
        // developer has to know it.
        $this->writeEnv('back', '.env', "APP_NAME=Legacy\n");
        $this->writeEnv('back', '.env.development', "APP_NAME=Glitchvy\n");

        $lines = glitchvy_env_ignored_report($this->fixtureDir.'/back', 'development');

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('APP_NAME', $lines[0]);
        $this->assertStringContainsString('with another value', $lines[0]);
        $this->assertStringNotContainsString('Legacy', $lines[0]);
    }

    public function test_a_missing_file_of_the_mode_is_noticed(): void
    {
        $notice = glitchvy_env_mode_file_notice($this->fixtureDir.'/back', 'development');

        $this->assertNotNull($notice);
        $this->assertStringContainsString('does not exist', $notice);
        $this->assertStringContainsString('.env.development', $notice);

        $this->writeEnv('back', '.env.development', "APP_NAME=Glitchvy\n");

        $this->assertNull(glitchvy_env_mode_file_notice($this->fixtureDir.'/back', 'development'));
    }

    public function test_the_tests_of_the_resolver_put_the_environment_of_the_process_back(): void
    {
        // The environment of the process is shared by every test of the
        // run: these tests clear the variables of the shell, so they put
        // them back. Without that, the tests that run after them find an
        // APP_ENV that is gone, and the mode of the application changes
        // (the mode names the file that decides, GitHub issue #63).
        $this->clearShell();

        $this->assertFalse(getenv('APP_ENV'));
        $this->assertArrayNotHasKey('APP_ENV', $_ENV);

        $this->restoreShell();

        $captured = $this->shellState['APP_ENV'];

        $this->assertSame($captured['shell'], getenv('APP_ENV'));
        $this->assertSame($captured['env'], $_ENV['APP_ENV'] ?? null);
        $this->assertSame($captured['server'], $_SERVER['APP_ENV'] ?? null);
    }

    public function test_a_mode_of_local_names_no_file_that_decides(): void
    {
        // `local` is not a mode: the local variants never decide a port,
        // so a request for that mode names no file that decides.
        $this->assertNull(glitchvy_env_mode_name('local'));
        $this->assertNull(glitchvy_env_mode_name(''));
        $this->assertNull(glitchvy_env_mode_name('not a mode'));
        $this->assertSame('development', glitchvy_env_mode_name('development'));
    }

    /**
     * The template of the mode of the backend declares no port.
     *
     * The template is the file a developer copies to the env file of the
     * mode. A template that declares the port hides the origin of the port
     * behind a declaration that only repeats the default, so the template
     * names the knob (commented) and the origin of the default, the way the
     * model names it. The name of the template is assembled by parts,
     * because a real env file is a secret and the tools of the repository
     * have to keep both apart.
     */
    public function test_the_template_of_the_mode_declares_no_port(): void
    {
        $name = implode('', ['.env', '.development', '.example']);
        $template = (string) file_get_contents(__DIR__.'/../../'.$name);

        $this->assertSame(0, preg_match('/^SERVER_PORT=/m', $template));
        $this->assertStringContainsString('# SERVER_PORT=8000', $template);
        $this->assertStringContainsString('the default of Laravel (8000)', $template);
    }

    /**
     * @param  array<int, string>  $argv
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, notices: array<int, string>}
     */
    private function backendPort(array $argv = ['artisan']): array
    {
        return glitchvy_backend_port([
            'backDir' => $this->fixtureDir.'/back',
            'mode' => 'development',
            'argv' => $argv,
        ]);
    }

    /**
     * The port of the backend in the mode that the backend really runs in.
     *
     * @param  array<int, string>  $argv
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, notices: array<int, string>}
     */
    private function backendPortInItsOwnMode(array $argv = ['artisan']): array
    {
        return glitchvy_backend_port([
            'backDir' => $this->fixtureDir.'/back',
            'argv' => $argv,
        ]);
    }

    /**
     * @return array{port: int, source: string, origin: string, rejected: array<int, array{name: string, value: string, file: string, reason: string}>, notices: array<int, string>}
     */
    private function frontendPort(): array
    {
        return glitchvy_frontend_port([
            'frontDir' => $this->fixtureDir.'/front',
            'mode' => 'development',
        ]);
    }

    private function writeEnv(string $dir, string $name, string $content): void
    {
        file_put_contents($this->fixtureDir.'/'.$dir.'/'.$name, $content);
    }

    /**
     * The value of a variable of the shell, in every place it can live.
     *
     * @return array{shell: string|false, env: string|null, server: string|null}
     */
    private function shellValue(string $name): array
    {
        $shell = getenv($name);

        return [
            'shell' => $shell === false ? false : $shell,
            'env' => $_ENV[$name] ?? null,
            'server' => $_SERVER[$name] ?? null,
        ];
    }

    /**
     * Capture the variables of the shell, before the test clears them.
     */
    private function captureShell(): void
    {
        $this->shellState = [];

        foreach (self::SHELL_VARIABLES as $name) {
            $this->shellState[$name] = $this->shellValue($name);
        }
    }

    /**
     * Put the variables of the shell back, as they were.
     *
     * The environment of the process is shared by every test of the run:
     * a variable that these tests leave cleared changes the environment of
     * Laravel in the tests that run after them. Without an env file, an
     * APP_ENV that is gone makes Laravel fall back to production, and
     * that turns the demo data of the admin into a refused request.
     */
    private function restoreShell(): void
    {
        foreach ($this->shellState as $name => $state) {
            if ($state['shell'] === false) {
                putenv($name);
            } else {
                putenv($name.'='.$state['shell']);
            }

            if ($state['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $state['env'];
            }

            if ($state['server'] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $state['server'];
            }
        }
    }

    private function clearShell(): void
    {
        foreach (self::SHELL_VARIABLES as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }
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
