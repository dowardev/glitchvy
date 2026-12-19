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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeedDemoDataCommandTest extends TestCase
{
    /**
     * The event id of the first event of the demo.
     *
     * The demo derives its event ids from the name of its shape and
     * its index, so the id of the first event of the first shape is
     * the same on every run.
     */
    private const FIRST_DEMO_EVENT_ID = '59586724-cef4-4776-8abe-3072817482dd';

    public function test_it_seeds_the_demo_admin_and_project(): void
    {
        $exitCode = $this->seedDemo();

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
        $this->seedDemo();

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
        $this->seedDemo();

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();

        // The project is asserted before it is used, so a regression
        // in the creation of the project fails with a clear message.
        $this->assertNotNull($project);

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
        $this->seedDemo();

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first();
        $events = ErrorReport::where('project_id', $project->id)->count();
        $issues = Issue::where('project_id', $project->id)->count();

        $this->seedDemo();

        $this->assertSame($events, ErrorReport::where('project_id', $project->id)->count());
        $this->assertSame($issues, Issue::where('project_id', $project->id)->count());
    }

    public function test_it_does_not_touch_the_data_of_other_projects(): void
    {
        $project = Project::factory()->create();
        $event = ErrorReport::factory()->create(['project_id' => $project->id]);

        $this->seedDemo();

        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, ErrorReport::where('project_id', $project->id)->count());
        $this->assertSame(0, Issue::where('project_id', $project->id)->count());
    }

    public function test_it_accepts_a_password(): void
    {
        $this->seedDemo(['--password' => 'otra-clave']);

        $admin = User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first();

        $this->assertTrue(Hash::check('otra-clave', $admin->password));
        $this->assertFalse(Hash::check(DemoIssueDataSeeder::DEFAULT_PASSWORD, $admin->password));
    }

    public function test_it_never_prints_the_password(): void
    {
        $this->seedDemo(['--password' => 'otra-clave']);

        $output = Artisan::output();

        $this->assertStringContainsString(DemoIssueDataSeeder::ADMIN_EMAIL, $output);
        $this->assertStringNotContainsString('otra-clave', $output);
    }

    /**
     * The report never publishes a password.
     *
     * The report says who the demo account is and where its password
     * comes from, but the password itself stays out of the output:
     * the default one is published in the README and the chosen one
     * belongs to whoever chose it.
     */
    public function test_the_report_never_publishes_a_password(): void
    {
        $this->seedDemo(['--password' => 'otra-clave']);

        $output = Artisan::output();

        $this->assertStringNotContainsString('otra-clave', $output);
        $this->assertStringNotContainsString(DemoIssueDataSeeder::DEFAULT_PASSWORD, $output);
        $this->assertStringContainsString(DemoIssueDataSeeder::ADMIN_EMAIL, $output);
    }

    /**
     * The report of a run without a chosen password does not publish
     * the default password either.
     */
    public function test_the_report_never_publishes_the_default_password(): void
    {
        $this->seedDemo();

        $output = Artisan::output();

        $this->assertStringNotContainsString(DemoIssueDataSeeder::DEFAULT_PASSWORD, $output);
        $this->assertStringContainsString(DemoIssueDataSeeder::ADMIN_EMAIL, $output);
    }

    /**
     * The report names where the password of the demo account comes
     * from, so the reader knows which one to use.
     */
    public function test_the_report_names_the_source_of_the_password(): void
    {
        $this->seedDemo(['--password' => 'otra-clave']);

        $this->assertStringContainsString('--password', Artisan::output());

        $this->seedDemo();

        $this->assertStringContainsString('back/README.md', Artisan::output());
    }

    public function test_it_refuses_to_take_over_a_project_that_uses_the_demo_slug(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->create([
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG,
            'user_id' => $owner->id,
        ]);
        $event = ErrorReport::factory()->create(['project_id' => $project->id]);

        $exitCode = $this->seedDemo();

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

        $exitCode = $this->seedDemo();

        $this->assertSame(1, $exitCode);
        $this->assertTrue(Hash::check('la-clave-de-otro', $user->fresh()->password));
    }

    public function test_it_refuses_an_empty_password(): void
    {
        $exitCode = $this->seedDemo(['--password' => '']);

        $this->assertSame(1, $exitCode);
        $this->assertNull(User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first());
        $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());
    }

    public function test_a_failure_during_the_build_leaves_no_demo_project_and_no_demo_account(): void
    {
        $this->breakTheBuild();

        $this->runDemoDataAndExpectAFailure();

        // The transaction of the demo covers the whole command: a
        // failure in the middle leaves the database as it was, so
        // there is no half built demo project and no demo account.
        $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());
        $this->assertNull(User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first());
    }

    public function test_a_failure_during_the_build_leaves_the_account_password_unchanged(): void
    {
        $admin = User::factory()->create([
            'email' => DemoIssueDataSeeder::ADMIN_EMAIL,
            'password' => Hash::make('la-clave-original'),
        ]);
        Project::factory()->create([
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG,
            'user_id' => $admin->id,
        ]);

        $this->breakTheBuild();

        $this->runDemoDataAndExpectAFailure();

        // The password of the account is part of the same unit of
        // work: a failed rebuild does not change it.
        $this->assertTrue(Hash::check('la-clave-original', $admin->fresh()->password));
        $this->assertFalse(Hash::check(DemoIssueDataSeeder::DEFAULT_PASSWORD, $admin->fresh()->password));
    }

    /**
     * Make the build of the demo fail with a duplicate event id.
     *
     * The event id of the demo is deterministic, so the row of
     * another project that already owns it is enough to break the
     * build in the middle of the transaction.
     */
    private function breakTheBuild(): void
    {
        ErrorReport::factory()->create([
            'event_id' => self::FIRST_DEMO_EVENT_ID,
        ]);
    }

    /**
     * Run the demo and expect it to fail.
     *
     * The command reports the failure of the build and returns the
     * failure exit code, so the demo leaves nothing behind.
     */
    private function runDemoDataAndExpectAFailure(): void
    {
        $exitCode = $this->seedDemo();

        $this->assertSame(1, $exitCode);
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            $exitCode = $this->seedDemo();
        } finally {
            // The environment goes back to the one of the suite, so
            // the teardown of the database does not run in production.
            $this->app['env'] = 'testing';
        }

        $this->assertSame(1, $exitCode);
        $this->assertNull(User::where('email', DemoIssueDataSeeder::ADMIN_EMAIL)->first());
        $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());
    }

    /**
     * Run the demo command against the database of the suite.
     *
     * The command seeds the isolated sandbox by default, so the tests
     * that assert on the demo data have to name the connection they
     * want to write in.
     *
     * @param  array<string, string>  $parameters
     */
    private function seedDemo(array $parameters = []): int
    {
        return Artisan::call('glitchvy:demo-data', array_merge(['--database' => 'sqlite'], $parameters));
    }

    /**
     * The demo must land in the isolated sandbox by default.
     *
     * The sandbox is a SQLite file that belongs to the demo, so
     * running the command never writes in the database that the
     * application uses.
     */
    public function test_it_seeds_the_isolated_sandbox_by_default(): void
    {
        $sandbox = storage_path('framework/testing/demo-sandbox.sqlite');

        @mkdir(dirname($sandbox), 0777, true);
        @unlink($sandbox);

        $this->app['config']->set('database.connections.demo.database', $sandbox);

        try {
            $exitCode = Artisan::call('glitchvy:demo-data');

            $this->assertSame(0, $exitCode);

            $sandboxDatabase = DB::connection('demo');

            $this->assertSame(1, $sandboxDatabase->table('projects')->where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->count());
            $this->assertSame(7, $sandboxDatabase->table('issues')->count());
            $this->assertSame(100, $sandboxDatabase->table('error_reports')->count());

            // The database of the application is untouched.
            $this->assertNull(Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->first());

            // The default connection goes back to the one of the suite.
            $this->assertSame('sqlite', $this->app['config']->get('database.default'));

            // The output says how to run the application against the sandbox.
            $output = Artisan::output();

            $this->assertStringContainsString('DB_DATABASE', $output);
            $this->assertStringContainsString('demo@glitchvy.test', $output);
        } finally {
            @unlink($sandbox);
        }
    }

    public function test_it_refuses_an_unknown_database_connection(): void
    {
        $exitCode = Artisan::call('glitchvy:demo-data', ['--database' => 'does-not-exist']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('does-not-exist', Artisan::output());
    }

    public function test_it_refuses_an_empty_database_connection(): void
    {
        $exitCode = Artisan::call('glitchvy:demo-data', ['--database' => '']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--database', Artisan::output());
    }
}
