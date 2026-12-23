<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Support\IssueResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class IssueGroupingTest extends \Tests\TestCase
{
    /**
     * The stack of the failure the events of this test share.
     */
    private const STACK = <<<'STACK'
        TypeError: Glitchvy::handle(): Argument #1 ($id) must be of type int, string given
            at App\Http\Controllers\UserController->update (/app/Http/Controllers/UserController.php:42)
            at App\Http\Controllers\Controller->callAction (/app/Http/Controllers/Controller.php:90)
        STACK;

    public function test_two_events_with_the_same_fingerprint_share_one_issue(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));
        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $this->assertSame(1, Issue::count());
        $this->assertSame(2, Issue::first()->event_count);
        $this->assertSame(2, ErrorReport::count());
    }

    public function test_events_with_a_different_fingerprint_get_a_different_issue(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));
        $this->ingest($key, $this->payload([
            'event_id' => (string) Str::uuid(),
            'error_name' => 'OtherException',
        ]));

        $this->assertSame(2, Issue::count());
    }

    public function test_the_same_error_in_two_projects_gets_two_issues(): void
    {
        $first = Project::factory()->create();
        $second = Project::factory()->create();

        $this->ingest($this->apiKey($first), $this->payload(['event_id' => (string) Str::uuid()]));
        $this->ingest($this->apiKey($second), $this->payload(['event_id' => (string) Str::uuid()]));

        $this->assertSame(2, Issue::count());
        $this->assertSame(1, Issue::where('project_id', $first->id)->count());
        $this->assertSame(1, Issue::where('project_id', $second->id)->count());
    }

    public function test_the_issue_counts_the_distinct_affected_users(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid(), 'user_id' => 7]));
        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid(), 'user_id' => 7]));
        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid(), 'user_id' => 9]));

        $issue = Issue::first();

        $this->assertSame(3, $issue->event_count);
        $this->assertSame(2, $issue->users_affected);
    }

    public function test_an_event_without_a_user_does_not_count_as_an_affected_user(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $this->assertSame(0, Issue::first()->users_affected);
    }

    public function test_the_issue_tracks_the_first_and_the_last_seen(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $firstSeen = Issue::first()->first_seen_at;

        $this->travel(5)->minutes();

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $issue = Issue::first();

        $this->assertTrue($firstSeen->equalTo($issue->first_seen_at));
        $this->assertTrue($issue->last_seen_at->greaterThan($issue->first_seen_at));
    }

    public function test_the_issue_keeps_the_most_severe_level_of_its_events(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload([
            'event_id' => (string) Str::uuid(),
            'level' => 'warning',
        ]));
        $this->ingest($key, $this->payload([
            'event_id' => (string) Str::uuid(),
            'level' => 'critical',
        ]));

        $this->assertSame('critical', Issue::first()->level);
    }

    public function test_a_repeated_event_id_is_not_counted_twice(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);
        $eventId = (string) Str::uuid();

        $this->ingest($key, $this->payload(['event_id' => $eventId]));
        $this->ingest($key, $this->payload(['event_id' => $eventId]));

        $this->assertSame(1, ErrorReport::count());
        $this->assertSame(1, Issue::first()->event_count);
    }

    public function test_every_event_belongs_to_its_issue(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $issue = Issue::first();

        $this->assertSame($issue->id, ErrorReport::first()->issue_id);
        $this->assertSame($issue->id, $issue->last_error_report_id);
    }

    public function test_the_backfill_groups_the_events_that_already_exist(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(3)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'user_id' => 5,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $this->assertSame(1, Issue::count());

        $issue = Issue::first();

        $this->assertSame(3, $issue->event_count);
        $this->assertSame(1, $issue->users_affected);
        $this->assertSame(3, ErrorReport::where('issue_id', $issue->id)->count());
    }

    public function test_the_backfill_can_be_run_twice_without_counting_twice(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();
        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $this->assertSame(1, Issue::count());
        $this->assertSame(2, Issue::first()->event_count);
    }

    public function test_the_backfill_of_a_project_leaves_the_other_projects_alone(): void
    {
        $first = Project::factory()->create();
        $second = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $first->id,
            'error_name' => 'TypeError',
            'error_stack' => self::STACK,
        ]);
        ErrorReport::factory()->create([
            'project_id' => $second->id,
            'error_name' => 'TypeError',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => $first->id])->assertSuccessful();

        $this->assertSame(1, Issue::where('project_id', $first->id)->count());
        $this->assertSame(0, Issue::where('project_id', $second->id)->count());
    }

    public function test_a_deleted_issue_does_not_swallow_the_new_events(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $issue = Issue::first();
        $issue->delete();

        $this->ingest($key, $this->payload(['event_id' => (string) Str::uuid()]));

        $deleted = Issue::withTrashed()->find($issue->id);

        $this->assertNotNull($deleted->deleted_at);
        $this->assertSame(1, $deleted->event_count);
        $this->assertSame(1, ErrorReport::whereNull('issue_id')->count());
    }

    public function test_the_rebuild_aggregates_in_the_database_and_does_not_load_the_events(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        for ($i = 0; $i < 25; $i++) {
            $this->ingest($key, $this->payload([
                'user_id' => $i < 20 ? 5 : 6,
            ]));
        }

        $issue = Issue::firstOrFail();

        DB::enableQueryLog();
        DB::flushQueryLog();

        (new IssueResolver())->rebuild($issue);

        $selects = collect(DB::getQueryLog())
            ->filter(fn ($query) => str_starts_with(strtolower(trim($query['query'])), 'select')
                && str_contains($query['query'], 'from "error_reports"'))
            ->count();

        DB::disableQueryLog();

        // The events of an issue are the biggest set of rows of the
        // product: the rebuild asks the database for the counters, the
        // latest event and the levels, it does not read them all.
        $this->assertLessThanOrEqual(4, $selects);
        $this->assertSame(25, $issue->fresh()->event_count);
        $this->assertSame(2, $issue->fresh()->users_affected);
    }

    public function test_the_backfill_accepts_the_name_of_a_project(): void
    {
        $project = Project::factory()->create(['name' => 'my-app']);

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => 'my-app'])->assertSuccessful();

        $this->assertSame(1, Issue::count());
        $this->assertSame(2, Issue::first()->event_count);
    }

    public function test_the_backfill_resolves_a_numeric_project_option_as_the_id_first(): void
    {
        Project::factory()->create(['name' => 'my-app', 'slug' => 'my-app']);
        $second = Project::factory()->create(['name' => 'other-app', 'slug' => 'other-app']);
        $numeric = Project::factory()->create(['name' => '2', 'slug' => '2']);

        ErrorReport::factory()->create([
            'project_id' => $second->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        ErrorReport::factory()->create([
            'project_id' => $numeric->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => (string) $second->id])->assertSuccessful();

        // The numeric option selects the project with that id, not the
        // one whose name and slug are the same number.
        $this->assertSame(1, Issue::where('project_id', $second->id)->count());
        $this->assertSame(0, Issue::where('project_id', $numeric->id)->count());
    }

    public function test_the_backfill_accepts_a_numeric_name_when_no_project_has_that_id(): void
    {
        $numeric = Project::factory()->create(['name' => '2', 'slug' => '2']);

        ErrorReport::factory()->create([
            'project_id' => $numeric->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => '2'])->assertSuccessful();

        $this->assertSame(1, Issue::where('project_id', $numeric->id)->count());
    }

    public function test_the_backfill_fails_when_the_project_does_not_exist(): void
    {
        Project::factory()->create(['name' => 'my-app']);

        ErrorReport::factory()->create([
            'project_id' => Project::first()->id,
            'error_name' => 'TypeError',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => 'does-not-exist'])->assertFailed();

        $this->assertSame(0, Issue::count());
    }

    public function test_the_backfill_repairs_the_counters_of_an_interrupted_run(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(3)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'user_id' => 5,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        // An interrupted run leaves the events attached to their issue
        // without the counters rebuilt: the events are there and the
        // counters of the issue are not.
        DB::table('issues')->update(['event_count' => 0, 'users_affected' => 0]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $issue = Issue::first();

        $this->assertSame(3, $issue->event_count);
        $this->assertSame(1, $issue->users_affected);
    }

    public function test_a_concurrent_ingest_cannot_lower_the_level_of_the_issue(): void
    {
        $project = Project::factory()->create();
        $key = $this->apiKey($project);

        // The level of the issue is read before it is written. Another
        // ingest that raises the level in between must not be undone
        // by the write of the first one.
        $competed = false;

        DB::listen(function ($query) use (&$competed) {
            if ($competed) {
                return;
            }

            if (! str_starts_with(strtolower(trim($query->sql)), 'select')) {
                return;
            }

            if (! str_contains($query->sql, 'issues') || ! str_contains($query->sql, 'fingerprint')) {
                return;
            }

            // The competing ingest only happens when the issue is
            // already there.
            if (DB::table('issues')->count() === 0) {
                return;
            }

            $competed = true;

            DB::table('issues')->update(['level' => 'critical']);
        });

        $this->ingest($key, $this->payload(['level' => 'error']));

        $this->assertSame('critical', Issue::first()->level);
    }

    public function test_the_latest_event_of_the_issue_is_the_newest_one_and_not_the_last_one_that_arrived(): void
    {
        $project = Project::factory()->create();

        $older = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $newer = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $resolver = new IssueResolver();

        $resolver->resolve($project, $newer);
        $resolver->resolve($project, $older);

        $issue = Issue::firstOrFail();

        $this->assertSame($newer->id, $issue->last_error_report_id);
        $this->assertSame(2, $issue->event_count);
    }

    public function test_a_late_arriving_older_event_does_not_overwrite_the_metadata_of_the_issue(): void
    {
        $project = Project::factory()->create();

        $older = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'the message of the older event',
            'error_stack' => self::STACK,
        ]);

        $newer = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'the message of the newer event',
            'error_stack' => self::STACK,
        ]);

        $resolver = new IssueResolver();

        $resolver->resolve($project, $newer);
        $resolver->resolve($project, $older);

        $issue = Issue::firstOrFail();

        $this->assertSame($newer->id, $issue->last_error_report_id);
        $this->assertSame('the message of the newer event', $issue->error_message);
    }

    public function test_the_rebuild_recomputes_the_level_of_the_issue_from_its_events(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'level' => 'error',
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        // The issue says critical, but its only event is an error.
        DB::table('issues')->update(['level' => 'critical']);

        (new IssueResolver())->rebuild(Issue::firstOrFail());

        $this->assertSame('error', Issue::first()->level);
    }

    public function test_the_dry_run_does_not_repair_the_counters_of_the_issues(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        // An interrupted run leaves the counters behind: the dry run
        // is a preview, so it must not repair them.
        DB::table('issues')->update(['event_count' => 0, 'users_affected' => 0]);

        $this->artisan('glitchvy:backfill-issues', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Issue::first()->event_count);
        $this->assertSame(0, Issue::first()->users_affected);
    }

    public function test_the_dry_run_reports_the_issues_it_would_rebuild(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        DB::table('issues')->update(['event_count' => 0]);

        $this->artisan('glitchvy:backfill-issues', ['--dry-run' => true])
            ->expectsOutputToContain('would rebuild 1 issue(s)')
            ->assertSuccessful();
    }

    /**
     * The drift detection of a project must not read the history of
     * the other projects: the work of a scoped run has to grow with
     * the project it was asked for, not with the error history of the
     * whole instance.
     */
    public function test_the_drift_detection_of_a_project_does_not_read_the_issues_of_the_other_projects(): void
    {
        $project = Project::factory()->create();
        $other = Project::factory()->create();

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        ErrorReport::factory()->count(2)->create([
            'project_id' => $other->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        // The counters of every issue are wrong: an interrupted run
        // left them behind.
        DB::table('issues')->update(['event_count' => 0, 'users_affected' => 0]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->artisan('glitchvy:backfill-issues', ['--project' => $project->id])->assertSuccessful();

        $log = DB::getQueryLog();
        DB::disableQueryLog();

        // The queries of the drift detection are the ones that join
        // the issues with their events.
        $driftQueries = array_values(array_filter(
            $log,
            fn (array $entry): bool => (bool) preg_match('/join ["`]issues["`]/', $entry['query']),
        ));

        $this->assertNotEmpty($driftQueries, 'The drift detection has to run its own queries.');

        foreach ($driftQueries as $entry) {
            $this->assertStringContainsString(
                'project_id',
                $entry['query'],
                'The drift detection of a scoped run has to be scoped to the project.',
            );

            $this->assertContains(
                (int) $project->id,
                $entry['bindings'],
                'The scope of the drift detection has to be the selected project.',
            );
        }
    }

    /**
     * The command says what it really rebuilds: the repair does not
     * only touch the counters of an issue, it rewrites the level, the
     * title, the error fields, the latest event, the timestamps and
     * the affected users.
     */
    public function test_the_repair_reports_the_whole_scope_of_the_rebuild(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        DB::table('issues')->update(['event_count' => 0]);

        $this->artisan('glitchvy:backfill-issues', ['--dry-run' => true])
            ->expectsOutputToContain('would rebuild 1 issue(s): the level, the title, the error fields, the latest event, the timestamps and the affected users.')
            ->assertSuccessful();

        $this->artisan('glitchvy:backfill-issues')
            ->expectsOutputToContain('Rebuilt 1 issue(s): the level, the title, the error fields, the latest event, the timestamps and the affected users.')
            ->assertSuccessful();
    }

    /**
     * The live path and the backfill path are the same pipeline: an
     * issue grouped by one and by the other has to end in the same
     * state.
     */
    public function test_the_live_path_and_the_backfill_path_leave_the_issue_in_the_same_state(): void
    {
        $live = Project::factory()->create();
        $backfilled = Project::factory()->create();

        $liveReport = ErrorReport::factory()->create([
            'project_id' => $live->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'level' => 'error',
            'user_id' => 42,
        ]);

        $backfilledReport = ErrorReport::factory()->create([
            'project_id' => $backfilled->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'level' => 'error',
            'user_id' => 42,
        ]);

        $liveIssue = (new IssueResolver())->resolve($live, $liveReport);
        $backfilledIssue = (new IssueResolver())->groupAndCount($backfilledReport);

        $this->assertNotNull($liveIssue);
        $this->assertNotNull($backfilledIssue);

        $this->assertSame($liveIssue->event_count, $backfilledIssue->event_count);
        $this->assertSame($liveIssue->users_affected, $backfilledIssue->users_affected);
        $this->assertSame($liveIssue->level, $backfilledIssue->level);
        $this->assertSame($liveIssue->title, $backfilledIssue->title);
        $this->assertSame($liveIssue->error_name, $backfilledIssue->error_name);
        $this->assertSame($liveIssue->error_message, $backfilledIssue->error_message);

        // Each issue points at its own event.
        $this->assertSame($liveReport->id, $liveIssue->last_error_report_id);
        $this->assertSame($backfilledReport->id, $backfilledIssue->last_error_report_id);
    }

    /**
     * The live path and the rebuild path read the same mapping of
     * severities: the level of an issue is the most severe level of
     * its events, and it stays that way after a rebuild.
     */
    public function test_the_live_path_and_the_rebuild_path_agree_on_the_level_of_an_issue(): void
    {
        $project = Project::factory()->create();

        $warning = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'level' => 'warning',
        ]);

        $critical = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'level' => 'critical',
        ]);

        $resolver = new IssueResolver();

        $resolver->resolve($project, $warning);
        $issue = $resolver->resolve($project, $critical);

        $this->assertSame('critical', $issue->level);

        $resolver->rebuild($issue);

        $this->assertSame('critical', $issue->fresh()->level);
    }

    public function test_the_backfill_does_not_print_the_control_sequences_of_the_project_option(): void
    {
        Project::factory()->create(['name' => 'my-app']);

        $escape = chr(27);

        $exitCode = \Illuminate\Support\Facades\Artisan::call(
            'glitchvy:backfill-issues',
            ['--project' => "{$escape}[31mghost{$escape}[0m"]
        );

        $output = \Illuminate\Support\Facades\Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringNotContainsString($escape, $output);
        $this->assertStringContainsString('does not exist', $output);
    }

    public function test_the_backfill_rolls_back_the_count_when_the_attachment_fails(): void
    {
        $project = Project::factory()->create();

        $report = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        // The attachment of the event fails after the counter was
        // incremented: the event and its count are one unit of work.
        DB::statement(
            'CREATE TRIGGER fail_attach BEFORE UPDATE OF issue_id ON error_reports '
            ."BEGIN SELECT RAISE(ABORT, 'the attachment failed'); END"
        );

        $failure = null;

        try {
            (new IssueResolver())->groupAndCount($report);
        } catch (\Throwable $exception) {
            $failure = $exception;
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS fail_attach');
        }

        $this->assertNotNull($failure, 'The attachment should have failed.');
        $this->assertSame(0, Issue::count());
        $this->assertNull($report->fresh()->issue_id);
    }

    public function test_the_rebuild_leaves_the_counters_and_the_pivot_untouched_when_the_pivot_fails(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'user_id' => 5,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $issue = Issue::firstOrFail();

        // The issue is broken on purpose: its counters do not match
        // its events.
        DB::table('issues')->where('id', $issue->id)->update([
            'event_count' => 99,
            'users_affected' => 99,
        ]);

        $failed = false;

        // The insert of the pivot fails: the counters and the pivot of
        // the issue are one unit of work, and a failed unit of work
        // leaves the issue as it was.
        DB::listen(function ($query) use (&$failed) {
            if ($failed) {
                return;
            }

            $sql = strtolower($query->sql);

            if (! str_contains($sql, 'issue_users') || ! str_starts_with(ltrim($sql), 'insert')) {
                return;
            }

            $failed = true;

            throw new \RuntimeException('the pivot insert failed');
        });

        $failure = null;

        try {
            (new IssueResolver())->rebuild($issue);
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        $this->assertNotNull($failure, 'The rebuild should have failed.');
        $this->assertSame(99, (int) $issue->fresh()->event_count);
        $this->assertSame(99, (int) $issue->fresh()->users_affected);
        $this->assertSame(1, DB::table('issue_users')->where('issue_id', $issue->id)->count());
    }

    public function test_the_rebuild_locks_the_issue_before_it_reads_the_aggregates(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $issue = Issue::firstOrFail();

        $queries = [];

        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        (new IssueResolver())->rebuild($issue);

        $aggregates = null;

        foreach ($queries as $index => $sql) {
            if (str_contains($sql, 'error_reports')) {
                $aggregates = $index;

                break;
            }
        }

        // The row of the issue is locked before the aggregates are
        // read: a concurrent ingest waits for the rebuild instead of
        // incrementing counters that the rebuild overwrites.
        $this->assertStringContainsString('issues', $queries[0] ?? '');
        $this->assertNotNull($aggregates);
        $this->assertGreaterThan(0, $aggregates);
    }

    public function test_the_drift_detection_notices_a_pivot_with_another_user(): void
    {
        $project = Project::factory()->create();

        foreach ([5, 7] as $userId) {
            ErrorReport::factory()->create([
                'project_id' => $project->id,
                'error_name' => 'TypeError',
                'error_message' => 'must be of type int',
                'error_stack' => self::STACK,
                'user_id' => $userId,
            ]);
        }

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $issue = Issue::firstOrFail();

        // The pivot of the affected users keeps the number of rows but
        // replaces a user with another one: the counters still look
        // fine, only the identities say the truth.
        DB::table('issue_users')->where('issue_id', $issue->id)->where('user_id', 7)->update(['user_id' => 9]);

        $this->assertContains($issue->id, (new IssueResolver())->driftedIssueIds());

        // A rerun repairs the pivot of the issue.
        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $users = DB::table('issue_users')->where('issue_id', $issue->id)->pluck('user_id')->all();

        $this->assertEqualsCanonicalizing([5, 7], $users);
        $this->assertSame(2, (int) $issue->fresh()->users_affected);
    }

    public function test_the_drift_detection_notices_a_missing_row_in_the_pivot_of_the_users(): void
    {
        $project = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'user_id' => 5,
        ]);

        ErrorReport::factory()->create([
            'project_id' => $project->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
            'user_id' => 7,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $issue = Issue::firstOrFail();

        // The pivot of the affected users loses a row, but the counter
        // of the issue still counts it: only the pivot says the truth.
        DB::table('issue_users')->where('issue_id', $issue->id)->delete();

        $this->assertContains($issue->id, (new IssueResolver())->driftedIssueIds());

        // A rerun repairs the pivot of the issue.
        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        $this->assertSame(2, DB::table('issue_users')->where('issue_id', $issue->id)->count());
        $this->assertSame(2, (int) $issue->fresh()->users_affected);
    }

    public function test_the_backfill_of_a_project_does_not_repair_the_counters_of_the_other_projects(): void
    {
        $first = Project::factory()->create();
        $second = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $first->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        ErrorReport::factory()->create([
            'project_id' => $second->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        // Both issues are broken: their counters do not match their
        // events.
        DB::table('issues')->update(['event_count' => 0]);

        $this->artisan('glitchvy:backfill-issues', ['--project' => (string) $first->id])
            ->assertSuccessful();

        $issues = Issue::orderBy('id')->get();

        $this->assertSame(1, (int) $issues[0]->event_count);
        $this->assertSame(0, (int) $issues[1]->event_count);
    }

    public function test_the_dry_run_of_a_project_reports_only_the_drift_of_that_project(): void
    {
        $first = Project::factory()->create();
        $second = Project::factory()->create();

        ErrorReport::factory()->create([
            'project_id' => $first->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        ErrorReport::factory()->create([
            'project_id' => $second->id,
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ]);

        $this->artisan('glitchvy:backfill-issues')->assertSuccessful();

        DB::table('issues')->update(['event_count' => 0]);

        $this->artisan('glitchvy:backfill-issues', [
            '--project' => (string) $first->id,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('would rebuild 1 issue(s)')
            ->assertSuccessful();
    }

    /**
     * Create an API key for the project and return its plaintext.
     */
    private function apiKey(Project $project): string
    {
        $plainKey = 'gv_'.Str::random(40);

        ApiKey::create([
            'project_id' => $project->id,
            'name' => 'Test Key',
            'key_hash' => Hash::make($plainKey),
            'key_prefix' => substr($plainKey, 0, 8),
        ]);

        return $plainKey;
    }

    /**
     * Send an event to the ingest endpoint.
     */
    private function ingest(string $key, array $payload)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$key,
        ])->postJson('/api/glitchvy/errors', $payload);
    }

    /**
     * Build the payload of an event.
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'event_id' => (string) Str::uuid(),
            'environment' => 'production',
            'level' => 'error',
            'error_name' => 'TypeError',
            'error_message' => 'must be of type int',
            'error_stack' => self::STACK,
        ], $overrides);
    }
}
