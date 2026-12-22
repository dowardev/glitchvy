<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Support\DemoPasswordSource;
use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeedDemoDataCommandTest extends TestCase
{
    public function test_it_seeds_the_demo_admin_and_project(): void
    {
        // The default password is only the default one when the
        // environment does not choose another, so the environment is
        // taken out of the way for this assertion.
        $exitCode = $this->withoutTheDemoPasswordInTheEnvironment(fn (): int => $this->seedDemo());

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
     *
     * The source is the one that is really in use, so the test takes
     * the environment out of the way and then puts it back: the
     * report has to name the default one and the environment one,
     * whichever is the real one.
     */
    public function test_the_report_names_the_source_of_the_password(): void
    {
        $this->seedDemo(['--password' => 'otra-clave']);

        $this->assertStringContainsString('--password', Artisan::output());

        $this->withoutTheDemoPasswordInTheEnvironment(function (): void {
            $this->seedDemo();

            $this->assertStringContainsString('back/README.md', Artisan::output());
        });

        $this->withTheDemoPasswordInTheEnvironment('clave-del-entorno', function (): void {
            $this->seedDemo();

            $this->assertStringContainsString('GLITCHVY_DEMO_PASSWORD', Artisan::output());
        });
    }

    /**
     * The report never publishes the password that comes from the
     * environment either.
     */
    public function test_the_report_never_publishes_the_password_of_the_environment(): void
    {
        $this->withTheDemoPasswordInTheEnvironment('clave-del-entorno', function (): void {
            $this->seedDemo();
        });

        $output = Artisan::output();

        $this->assertStringNotContainsString('clave-del-entorno', $output);
        $this->assertStringContainsString('GLITCHVY_DEMO_PASSWORD', $output);
    }

    /**
     * The source of the password is an explicit value.
     *
     * The report of the command and the seeder agree on the source of
     * the password through a value that cannot be misspelled, so an
     * unknown source can never be reported as the wrong one.
     */
    public function test_the_password_source_is_an_explicit_value(): void
    {
        $source = (new DemoIssueDataSeeder)->passwordSource();

        $this->assertInstanceOf(DemoPasswordSource::class, $source);
    }

    /**
     * The sandbox has to be a file.
     *
     * An in-memory database belongs to the process that writes in it,
     * so the application, which runs in another process, would read an
     * empty database while the command announces a seeded demo.
     */
    public function test_it_refuses_an_in_memory_sandbox(): void
    {
        $this->app['config']->set('database.connections.demo.database', ':memory:');

        $exitCode = Artisan::call('glitchvy:demo-data');

        // The output of the command is read once: it is drained by
        // the first read.
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString(':memory:', $output);
        $this->assertStringContainsString('file', $output);
    }

    /**
     * A sandbox without a file is refused too.
     *
     * An empty SQLite path is not a file either: PDO opens a temporary
     * database that belongs to the process that writes in it, so the
     * application would read an empty database.
     */
    public function test_it_refuses_a_sandbox_without_a_file(): void
    {
        $this->app['config']->set('database.connections.demo.database', '');

        $exitCode = Artisan::call('glitchvy:demo-data');

        // The output of the command is read once: it is drained by
        // the first read.
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('file', $output);
    }

    /**
     * A connection without a file is refused too.
     *
     * An empty SQLite path cannot be opened, so the demo would fail
     * with the error of the driver instead of saying what to change.
     * The refusal names the connection, the setting and the file to
     * use.
     */
    public function test_it_refuses_a_connection_without_a_file(): void
    {
        $this->app['config']->set('database.connections.demo_alternative', [
            'driver' => 'sqlite',
            'database' => '',
            'prefix' => '',
        ]);

        $exitCode = Artisan::call('glitchvy:demo-data', ['--database' => 'demo_alternative']);

        // The output of the command is read once: it is drained by
        // the first read.
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('demo_alternative', $output);
        $this->assertStringContainsString('GLITCHVY_DEMO_DATABASE', $output);
        $this->assertStringContainsString('demo.sqlite', $output);
    }

    /**
     * A connection that belongs to a single process is warned about.
     *
     * An in-memory database of a connection that the operator chose
     * on purpose is seeded, but the application only sees the demo
     * when it reads from the same process, so the report has to say
     * it.
     */
    public function test_it_warns_when_the_seeded_database_belongs_to_a_single_process(): void
    {
        // The connection of the suite is an in-memory database.
        $exitCode = Artisan::call('glitchvy:demo-data', ['--database' => 'sqlite']);

        // The output of the command is read once: it is drained by
        // the first read.
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('belongs to a single process', $output);
    }

    /**
     * The refusal says what to change.
     *
     * An operator that hits the refusal has to be able to fix it
     * without looking the sandbox up somewhere else, so the message
     * names the connection, the setting and the file to use.
     */
    public function test_the_refusal_names_the_connection_and_the_sandbox_file(): void
    {
        $this->app['config']->set('database.connections.demo.database', ':memory:');

        $exitCode = Artisan::call('glitchvy:demo-data');

        // The output of the command is read once: it is drained by
        // the first read.
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('demo', $output);
        $this->assertStringContainsString('GLITCHVY_DEMO_DATABASE', $output);
        $this->assertStringContainsString('demo.sqlite', $output);
    }

    /**
     * The default connection of the application goes back to the one
     * it had when the demo fails.
     *
     * The demo writes in the connection that it names, so a failure
     * has to leave the application reading from where it was reading.
     * The default before the run has to be a different connection than
     * the seeded one, otherwise a restored default and a leaked default
     * look the same.
     */
    public function test_it_gives_the_default_connection_back_after_a_failure(): void
    {
        // The conflicting event is written before the default
        // connection moves, so it lands in the database of the suite.
        $this->breakTheBuild();

        $this->app['config']->set('database.default', 'mysql');
        DB::setDefaultConnection('mysql');

        try {
            $exitCode = $this->seedDemo();

            $this->assertSame(1, $exitCode);
            $this->assertSame('mysql', $this->app['config']->get('database.default'));
            $this->assertSame('mysql', DB::getDefaultConnection());
        } finally {
            $this->app['config']->set('database.default', 'sqlite');
            DB::setDefaultConnection('sqlite');
        }
    }

    /**
     * The demo project of the command is marked as demo.
     *
     * The marker is what makes the wipe of the demo safe, so the
     * project that the command creates carries it.
     */
    public function test_the_demo_project_of_the_command_is_marked_as_demo(): void
    {
        $this->seedDemo();

        $project = Project::where('slug', DemoIssueDataSeeder::PROJECT_SLUG)->firstOrFail();

        $this->assertTrue((bool) $project->is_demo);
    }

    /**
     * The command does not take over an ordinary project.
     *
     * A project of the demo account that is not marked as demo is not
     * the demo project, so the command keeps its data and seeds the
     * demo in a project of its own.
     */
    public function test_it_does_not_take_over_an_ordinary_project_of_the_demo_account(): void
    {
        $admin = User::factory()->create([
            'email' => DemoIssueDataSeeder::ADMIN_EMAIL,
        ]);
        $ordinary = Project::factory()->create([
            'name' => 'Demo App',
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG,
            'user_id' => $admin->id,
        ]);
        $event = ErrorReport::factory()->create(['project_id' => $ordinary->id]);

        $exitCode = $this->seedDemo();

        $this->assertSame(0, $exitCode);

        // The data of the ordinary project is intact.
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, ErrorReport::where('project_id', $ordinary->id)->count());

        // The demo landed in a project of its own, marked as demo.
        $demo = Project::where('user_id', $admin->id)
            ->where('is_demo', true)
            ->firstOrFail();

        $this->assertNotSame($ordinary->id, $demo->id);
        $this->assertSame(100, ErrorReport::where('project_id', $demo->id)->count());
    }

    // The command does not adopt a project on its own: the data of the
    // demo can be forged by anybody who can ingest an event, so owning
    // it does not make a project the demo. Only the operator can.
    public function test_it_does_not_adopt_a_project_that_owns_the_demo_data_without_the_operator(): void
    {
        $admin = User::factory()->create(['email' => DemoIssueDataSeeder::ADMIN_EMAIL]);
        $legacy = Project::factory()->create(['name' => 'Demo App', 'slug' => DemoIssueDataSeeder::PROJECT_SLUG, 'user_id' => $admin->id]);

        foreach (DemoIssueDataSeeder::shapes() as $shape) {
            for ($index = 0; $index < (int) $shape['count']; $index++) {
                ErrorReport::factory()->create(['project_id' => $legacy->id, 'event_id' => DemoIssueDataSeeder::eventIdFor(null, $shape['key'], $index)]);
            }
        }

        $exitCode = $this->seedDemo();

        $this->assertSame(0, $exitCode);

        // The project is not the demo: it was not marked and its data
        // was not touched.
        $this->assertFalse((bool) $legacy->fresh()->is_demo);
        $this->assertSame(100, ErrorReport::where('project_id', $legacy->id)->count());

        // The demo landed in a project of its own, marked as demo.
        $demo = Project::where('user_id', $admin->id)->where('is_demo', true)->firstOrFail();

        $this->assertNotSame($legacy->id, $demo->id);
        $this->assertSame(100, ErrorReport::where('project_id', $demo->id)->count());
    }

    // The operator names the legacy project, and only then it is
    // adopted: the act is explicit and the demo data is still the
    // guard that says the named project is the demo.
    public function test_it_adopts_the_demo_project_named_by_the_operator(): void
    {
        $admin = User::factory()->create(['email' => DemoIssueDataSeeder::ADMIN_EMAIL]);
        $legacy = Project::factory()->create(['name' => 'Demo App', 'slug' => DemoIssueDataSeeder::PROJECT_SLUG, 'user_id' => $admin->id]);

        foreach (DemoIssueDataSeeder::shapes() as $shape) {
            for ($index = 0; $index < (int) $shape['count']; $index++) {
                ErrorReport::factory()->create(['project_id' => $legacy->id, 'event_id' => DemoIssueDataSeeder::eventIdFor(null, $shape['key'], $index)]);
            }
        }

        $exitCode = $this->seedDemo(['--adopt-legacy' => DemoIssueDataSeeder::PROJECT_SLUG]);

        $this->assertSame(0, $exitCode);

        // The named project was adopted and the demo was rebuilt in it:
        // there is no second demo beside it.
        $this->assertTrue((bool) $legacy->fresh()->is_demo);
        $this->assertSame(1, Project::where('user_id', $admin->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $legacy->id)->count());
    }

    // A project that does not own the data of the demo is not adopted,
    // even when the operator names it: the data is the guard, so its
    // data is not touched.
    public function test_it_refuses_to_adopt_a_project_that_does_not_own_the_demo_data(): void
    {
        $admin = User::factory()->create(['email' => DemoIssueDataSeeder::ADMIN_EMAIL]);
        $ordinary = Project::factory()->create(['name' => 'Ordinary', 'slug' => 'ordinary-app', 'user_id' => $admin->id]);
        $event = ErrorReport::factory()->create(['project_id' => $ordinary->id]);

        $exitCode = $this->seedDemo(['--adopt-legacy' => 'ordinary-app']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ordinary-app', Artisan::output());

        // The project was not adopted and its data is intact.
        $this->assertFalse((bool) $ordinary->fresh()->is_demo);
        $this->assertSame(1, ErrorReport::where('project_id', $ordinary->id)->count());
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
    }

    public function test_it_refuses_to_adopt_a_project_that_does_not_exist(): void
    {
        $exitCode = $this->seedDemo(['--adopt-legacy' => 'missing-app']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('missing-app', Artisan::output());
    }

    public function test_it_refuses_an_empty_adoption_option(): void
    {
        $exitCode = $this->seedDemo(['--adopt-legacy' => '']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--adopt-legacy', Artisan::output());
    }

    // An option without a value is not the same thing as an option
    // that was not given: the operator asked for the adoption, so the
    // command refuses instead of seeding another demo project and
    // reporting success.
    public function test_it_refuses_an_adoption_option_without_a_value(): void
    {
        $exitCode = $this->seedDemo(['--adopt-legacy' => null]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--adopt-legacy', Artisan::output());

        // Nothing was seeded: the refusal happens before any write.
        $this->assertSame(0, Project::count());
        $this->assertDatabaseMissing('users', ['email' => DemoIssueDataSeeder::ADMIN_EMAIL]);
    }

    // A failed adoption leaves the database exactly as it was: the
    // demo account and the demo project of the failure are not left
    // behind.
    public function test_it_leaves_the_database_untouched_when_the_adoption_fails(): void
    {
        $owner = User::factory()->create();
        $ordinary = Project::factory()->create(['name' => 'Ordinary', 'slug' => 'ordinary-app', 'user_id' => $owner->id]);
        $event = ErrorReport::factory()->create(['project_id' => $ordinary->id]);

        $exitCode = $this->seedDemo(['--adopt-legacy' => 'ordinary-app']);

        $this->assertSame(1, $exitCode);

        // The failure left no trace: the account of the demo, the
        // project of the demo and its data are not there.
        $this->assertDatabaseMissing('users', ['email' => DemoIssueDataSeeder::ADMIN_EMAIL]);
        $this->assertSame(1, User::count());
        $this->assertSame(1, Project::count());
        $this->assertSame(1, ErrorReport::count());
        $this->assertFalse((bool) $ordinary->fresh()->is_demo);
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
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

        $this->breakTheBuild($admin);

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
     *
     * The event id is built from the slug of the demo project, and the
     * demo project is not recognized by its slug anymore, so the break
     * covers every slug that the demo can use: the plain one and the
     * one that carries the id of the admin.
     */
    private function breakTheBuild(?User $admin = null): void
    {
        $slugs = [DemoIssueDataSeeder::PROJECT_SLUG];

        if ($admin !== null) {
            $slugs[] = DemoIssueDataSeeder::PROJECT_SLUG.'-'.$admin->id;
        }

        foreach ($slugs as $slug) {
            ErrorReport::factory()->create([
                'event_id' => DemoIssueDataSeeder::eventIdFor($slug, 'type-error', 0),
            ]);
        }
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
     * Run the callback without the demo password in the environment.
     *
     * The password of the demo comes from the environment when it is
     * there, so the tests that need the default one take it out of
     * the way and put it back afterwards.
     */
    private function withoutTheDemoPasswordInTheEnvironment(callable $callback): mixed
    {
        return $this->withTheDemoPasswordInTheEnvironment(null, $callback);
    }

    /**
     * Run the callback with the demo password in the environment.
     *
     * A null value takes the variable out of the environment, and any
     * other value puts it there.
     */
    private function withTheDemoPasswordInTheEnvironment(?string $value, callable $callback): mixed
    {
        $previousProcess = getenv('GLITCHVY_DEMO_PASSWORD');
        $previousEnv = $_ENV['GLITCHVY_DEMO_PASSWORD'] ?? null;
        $previousServer = $_SERVER['GLITCHVY_DEMO_PASSWORD'] ?? null;

        if ($value === null) {
            putenv('GLITCHVY_DEMO_PASSWORD');
            unset($_ENV['GLITCHVY_DEMO_PASSWORD'], $_SERVER['GLITCHVY_DEMO_PASSWORD']);
        } else {
            putenv("GLITCHVY_DEMO_PASSWORD={$value}");
            $_ENV['GLITCHVY_DEMO_PASSWORD'] = $value;
            $_SERVER['GLITCHVY_DEMO_PASSWORD'] = $value;
        }

        try {
            return $callback();
        } finally {
            if (is_string($previousProcess)) {
                putenv("GLITCHVY_DEMO_PASSWORD={$previousProcess}");
            } else {
                putenv('GLITCHVY_DEMO_PASSWORD');
            }

            if ($previousEnv === null) {
                unset($_ENV['GLITCHVY_DEMO_PASSWORD']);
            } else {
                $_ENV['GLITCHVY_DEMO_PASSWORD'] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER['GLITCHVY_DEMO_PASSWORD']);
            } else {
                $_SERVER['GLITCHVY_DEMO_PASSWORD'] = $previousServer;
            }
        }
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
