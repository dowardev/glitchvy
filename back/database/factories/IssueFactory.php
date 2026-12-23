<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Database\Factories;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class IssueFactory extends Factory
{
    protected $model = Issue::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'fingerprint' => hash('sha256', Str::uuid()->toString()),
            'title' => $this->faker->word().'Exception — app/Foo.php',
            'error_name' => $this->faker->word().'Exception',
            'error_message' => $this->faker->sentence(),
            'level' => $this->faker->randomElement(['debug', 'info', 'warning', 'error', 'critical']),
            'status' => 'open',
            'event_count' => 1,
            'users_affected' => 0,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ];
    }
};
