<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use App\Support\DemoPasswordSource;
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
                            {--database=demo : The database connection to seed (the isolated sandbox by default)}
                            {--adopt-legacy= : The slug of the demo project of the versions before the marker, adopted only when the operator names it}';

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

        $adoption = $this->option('adopt-legacy');

        if ($adoption === null) {
            // An option given without a value is not the same thing
            // as an option that was not given: the operator asked for
            // the adoption, so the command refuses instead of seeding
            // another demo project and reporting success.
            if ($this->input->hasParameterOption('--adopt-legacy')) {
                $this->error('The --adopt-legacy option needs the slug of the project to adopt.');

                return self::FAILURE;
            }
        } elseif (! is_string($adoption) || trim($adoption) === '') {
            $this->error('The --adopt-legacy option cannot be empty.');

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

        // An in-memory database belongs to the process that writes in
        // it, so the application, which runs in another process, would
        // read an empty database while the command announces a seeded
        // demo. The sandbox has to be a file. An empty SQLite path is
        // not a file either: it cannot be opened at all, so the demo
        // would fail with the error of the driver instead of saying
        // what to change.
        $driver = config("database.connections.{$connection}.driver");
        $database = config("database.connections.{$connection}.database");
        $inMemory = is_string($database) && str_contains($database, ':memory:');
        $withoutFile = $driver === 'sqlite' && is_string($database) && trim($database) === '';

        if ($withoutFile) {
            $this->error("The database of the [{$connection}] connection is not a file: the [database] setting is empty, so the demo cannot be written in it. Use a file instead: set the [database] setting of the [{$connection}] connection to a file, or point the GLITCHVY_DEMO_DATABASE environment variable to one (the default sandbox is ".database_path('demo.sqlite').').');

            return self::FAILURE;
        }

        if ($inMemory && $connection === 'demo') {
            $this->error("The sandbox of the [{$connection}] connection is [{$database}], and a database that belongs to a single process is invisible to the application. Use a file instead: set the [database] setting of the [{$connection}] connection to a file, or point the GLITCHVY_DEMO_DATABASE environment variable to one (the default sandbox is ".database_path('demo.sqlite').').');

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

        // The adoption of a project of the versions before the marker is
        // the act of the operator: the data of the demo can be forged
        // by anybody who can ingest an event, so the command never
        // adopts a project on its own.
        if (is_string($adoption)) {
            $seeder->withLegacyAdoption(trim($adoption));
        }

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
    private function reportHowToRun(string $connection, DemoPasswordSource $passwordSource): void
    {
        $this->newLine();
        $this->line('Login: '.DemoIssueDataSeeder::ADMIN_EMAIL);

        // The source is an explicit value, so the report says the
        // real one and never guesses.
        $origin = match ($passwordSource) {
            DemoPasswordSource::Default => 'The password is the default one published in back/README.md.',
            DemoPasswordSource::Option => 'The password is the one you chose with the --password option.',
            DemoPasswordSource::Environment => 'The password is the one you chose with the GLITCHVY_DEMO_PASSWORD environment variable.',
        };

        $this->line($origin);

        if ($connection !== 'demo') {
            $this->line("The demo was seeded in the [{$connection}] connection.");

            $database = config("database.connections.{$connection}.database");

            // Only an in-memory database reaches the report: a
            // connection without a file is refused before the demo is
            // written, so there is no other case to warn about.
            if (is_string($database) && str_contains($database, ':memory:')) {
                $this->line('That database belongs to a single process, so the application only sees the demo when it reads from the same process.');
            }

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
