<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The application reads the env file of the mode (GitHub issue #63).
 *
 * The generic file (back/.env) does not decide anything: the mode names
 * the file that decides, and that file is the one the framework reads.
 */
class EnvironmentFileTest extends TestCase
{
    public function test_the_application_reads_the_file_of_the_mode(): void
    {
        // The suite runs with APP_ENV=testing (back/phpunit.xml), so the
        // file of the mode is the file of the testing.
        $this->assertSame('.env.testing', $this->app->environmentFile());
        $this->assertSame('testing', $this->app['env']);
    }

    public function test_the_generic_file_does_not_decide_the_mode_of_the_application(): void
    {
        // The generic file can declare an APP_ENV, but that declaration
        // does not reach the mode: the mode names the file that decides.
        $this->assertNotSame('.env', $this->app->environmentFile());
    }
}
