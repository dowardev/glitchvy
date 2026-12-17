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
