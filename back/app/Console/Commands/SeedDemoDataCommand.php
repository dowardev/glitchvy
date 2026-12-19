<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SeedDemoDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'glitchvy:demo-data
                            {--password= : The password of the demo admin (default: demo1234)}
                            {--database=demo : The database connection to seed (the isolated sandbox by default)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed a demo project with error data grouped into issues';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('The demo data is not seeded in production.');

            return self::FAILURE;
        }

        $password = $this->option('password');

        if ($password !== null && (! is_string($password) || trim($password) === '')) {
            $this->error('The --password option cannot be empty.');

            return self::FAILURE;
        }

        $connection = $this->option('database');

        if (! is_string($connection) || trim($connection) === '') {
            $this->error('The --database option cannot be empty.');

            return self::FAILURE;
        }

        $connection = trim($connection);

        if (! array_key_exists($connection, config('database.connections'))) {
            $this->error("The database connection [{$connection}] does not exist.");

            return self::FAILURE;
        }

        // The sandbox is a file of its own, so it needs its schema
        // before the demo can be seeded in it.
        if ($connection === 'demo' && $this->call('migrate', ['--database' => $connection, '--force' => true]) !== self::SUCCESS) {
            $this->error("The schema of the sandbox [{$connection}] could not be created.");

            return self::FAILURE;
        }

        $seeder = new DemoIssueDataSeeder;

        if (is_string($password)) {
            $seeder->withPassword($password);
        }

        $seeder->setCommand($this);

        $original = config('database.default');

        config(['database.default' => $connection]);
        DB::setDefaultConnection($connection);

        try {
            $seeder->run();
        } catch (RuntimeException $exception) {
            $this->restoreDefaultConnection($original);
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->restoreDefaultConnection($original);
            $this->error("The demo data could not be seeded in the [{$connection}] connection: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->restoreDefaultConnection($original);

        $this->reportHowToRun($connection, $seeder->passwordSource());

        return self::SUCCESS;
    }

    /**
     * Give the default connection back to the one of the application.
     *
     * The command writes in the connection that it names, and the
     * connection of the application goes back to its own, so the demo
     * never changes where the rest of the application reads from.
     */
    private function restoreDefaultConnection(mixed $original): void
    {
        config(['database.default' => $original]);
        DB::setDefaultConnection($original);
    }

    /**
     * Say how to run the application against the seeded data.
     *
     * The demo is only useful when the application reads from the
     * same database, so the command prints the exact command that
     * makes it so.
     *
     * The report names the account of the demo and where its password
     * comes from, but it never publishes the password itself: the
     * default one is written in the README and the chosen one belongs
     * to whoever chose it.
     */
    private function reportHowToRun(string $connection, string $passwordSource): void
    {
        $this->newLine();
        $this->line('Login: '.DemoIssueDataSeeder::ADMIN_EMAIL);

        if ($passwordSource === 'default') {
            $this->line('The password is the default one published in back/README.md.');
        } else {
            $origin = $passwordSource === 'option'
                ? 'the --password option'
                : 'the GLITCHVY_DEMO_PASSWORD environment variable';

            $this->line("The password is the one you chose with {$origin}.");
        }

        if ($connection !== 'demo') {
            $this->line("The demo was seeded in the [{$connection}] connection.");

            return;
        }

        $path = config('database.connections.demo.database');

        $this->line('Run the API against the sandbox with:');
        $this->line("  DB_CONNECTION=sqlite DB_DATABASE={$path} php artisan serve --port=8000");
        $this->line('And run the SPA with:');
        $this->line('  cd front && pnpm dev');
        $this->line('The SPA proxies the API to http://localhost:8000 by default.');
    }
}
