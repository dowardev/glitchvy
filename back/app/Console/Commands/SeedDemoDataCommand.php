<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Console\Commands;

use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Console\Command;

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
        $seeder = new DemoIssueDataSeeder;

        $password = $this->option('password');

        if (is_string($password) && $password !== '') {
            $seeder->withPassword($password);
        }

        $seeder->setCommand($this);

        $seeder->run();

        return self::SUCCESS;
    }
}
