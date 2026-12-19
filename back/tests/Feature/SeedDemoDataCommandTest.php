<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeedDemoDataCommandTest extends TestCase
{
    public function test_it_seeds_the_demo_admin_and_project(): void
    {
        $exitCode = Artisan::call('glitchvy:demo-data');

        $this->assertEquals(0, $exitCode);
        $this->assertStringContainsString(DemoIssueDataSeeder::ADMIN_EMAIL, Artisan::output());

        $admin = User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first();

        $this->assertNotNull($admin);
        $this->assertTrue(Hash::check(DemoIssueDataSeeder::DEFAULT_PASSWORD, $admin->password));

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();

        $this->assertNotNull($project);
        $this->assertSame($admin->id, $project->user_id);
    }

    public function test_it_groups_every_event_into_an_issue(): void
    {
        Artisan::call('glitchvy:demo-data');

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();

        $events = ErrorReport::where('project_id', $project->id)->get();

        // The demo has exactly 100 events, the amount that the README
        // documents. The assertion is exact, so a drift of the fixture
        // does not pass unnoticed.
        $this->assertSame(100, $events->count());
        $this->assertSame(0, $events->filter(fn ($event) => $event->issue_id === null)->count());

        $issues = Issue::where('project_id', $project->id)->get();

        $this->assertCount(7, $issues);

        // The counters of an issue are the count of its own events and
        // the count of the different users that hit it.
        foreach ($issues as $issue) {
            $ownEvents = $events->where('issue_id', $issue->id);

            $this->assertSame($ownEvents->count(), $issue->event_count);
            $this->assertSame($ownEvents->pluck('user_id')->unique()->count(), $issue->users_affected);
        }

        $this->assertSame($events->count(), $issues->sum('event_count'));
    }

    public function test_the_demo_covers_every_triage_status(): void
    {
        Artisan::call('glitchvy:demo-data');

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();

        // The statuses are the ones of the demo project, not the ones
        // of the whole database.
        $statuses = Issue::where('project_id', $project->id)
            ->pluck('status')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(Issue::STATUSES, $statuses);
    }

    public function test_it_can_be_run_twice_without_duplicating_the_data(): void
    {
        Artisan::call('glitchvy:demo-data');

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();
        $events = ErrorReport::where('project_id', $project->id)->count();
        $issues = Issue::where('project_id', $project->id)->count();

        Artisan::call('glitchvy:demo-data');

        $this->assertSame($events, ErrorReport::where('project_id', $project->id)->count());
        $this->assertSame($issues, Issue::where('project_id', $project->id)->count());
    }

    public function test_it_does_not_touch_the_data_of_other_projects(): void
    {
        $project = Project::factory()->create();
        $event = ErrorReport::factory()->create(['project_id' => $project->id]);

        Artisan::call('glitchvy:demo-data');

        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, ErrorReport::where('project_id', $project->id)->count());
        $this->assertSame(0, Issue::where('project_id', $project->id)->count());
    }

    public function test_it_accepts_a_password(): void
    {
        Artisan::call('glitchvy:demo-data', ['--password' => 'otra-clave']);

        $admin = User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first();

        $this->assertTrue(Hash::check('otra-clave', $admin->password));
        $this->assertFalse(Hash::check(DemoIssueDataSeeder::DEFAULT_PASSWORD, $admin->password));
    }

    public function test_it_never_prints_the_password(): void
    {
        Artisan::call('glitchvy:demo-data', ['--password' => 'otra-clave']);

        $output = Artisan::output();

        $this->assertStringContainsString(DemoIssueDataSeeder::ADMIN_EMAIL, $output);
        $this->assertStringNotContainsString('otra-clave', $output);
    }

    public function test_it_refuses_to_take_over_a_project_that_uses_the_demo_slug(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->create([
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG,
            'user_id' => $owner->id,
        ]);
        $event = ErrorReport::factory()->create(['project_id' => $project->id]);

        $exitCode = Artisan::call('glitchvy:demo-data');

        $this->assertSame(1, $exitCode);

        // The data of the project that was already there is intact.
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame($owner->id, $project->fresh()->user_id);
        $this->assertSame(0, ErrorReport::where('project_id', $project->id)->whereNotIn('id', [$event->id])->count());
    }

    public function test_it_refuses_to_reset_the_password_of_an_unrelated_account(): void
    {
        $user = User::factory()->create([
            'email' => DemoIssueDataSeeder::ADMIN_EMAIL,
            'password' => Hash::make('la-clave-de-otro'),
        ]);

        $exitCode = Artisan::call('glitchvy:demo-data');

        $this->assertSame(1, $exitCode);
        $this->assertTrue(Hash::check('la-clave-de-otro', $user->fresh()->password));
    }

    public function test_it_refuses_an_empty_password(): void
    {
        $exitCode = Artisan::call('glitchvy:demo-data', ['--password' => '']);

        $this->assertSame(1, $exitCode);
        $this->assertNull(User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first());
        $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            $exitCode = Artisan::call('glitchvy:demo-data');
        } finally {
            // The environment goes back to the one of the suite, so
            // the teardown of the database does not run in production.
            $this->app['env'] = 'testing';
        }

        $this->assertSame(1, $exitCode);
        $this->assertNull(User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first());
        $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());
    }
}
