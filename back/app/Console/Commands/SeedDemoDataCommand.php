<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Console\Command;
use RuntimeException;

class SeedDemoDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'glitchvy:demo-data
                            {--password= : The password of the demo admin (default: demo1234)}';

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

        $seeder = new DemoIssueDataSeeder;

        if (is_string($password)) {
            $seeder->withPassword($password);
        }

        $seeder->setCommand($this);

        try {
            $seeder->run();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
