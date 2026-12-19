<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class AdminIssueControllerTest extends \Tests\TestCase
{
    public function test_index_returns_the_issues(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->count(3)->create(['project_id' => $project->id]);

        $response = $this->getJson('/api/glitchvy/issues');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [['id', 'title', 'level', 'status', 'count', 'users_affected', 'first_seen_at', 'last_seen_at']],
            'next_cursor',
            'prev_cursor',
        ]);
        $this->assertCount(3, $response->json('data'));
    }

    public function test_index_only_returns_the_issues_of_the_owned_projects(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($owner);

        $owned = Project::factory()->create(['user_id' => $owner->id]);
        $foreign = Project::factory()->create(['user_id' => $other->id]);

        Issue::factory()->create(['project_id' => $owned->id]);
        Issue::factory()->create(['project_id' => $foreign->id]);

        $response = $this->getJson('/api/glitchvy/issues');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($owned->id, $response->json('data.0.project_id'));
    }

    public function test_index_filters_by_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create(['project_id' => $project->id, 'status' => 'open']);
        Issue::factory()->create(['project_id' => $project->id, 'status' => 'resolved']);

        $response = $this->getJson('/api/glitchvy/issues?status=resolved');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('resolved', $response->json('data.0.status'));
    }

    public function test_index_filters_by_level(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create(['project_id' => $project->id, 'level' => 'error']);
        Issue::factory()->create(['project_id' => $project->id, 'level' => 'warning']);

        $response = $this->getJson('/api/glitchvy/issues?level=warning');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('warning', $response->json('data.0.level'));
    }

    public function test_index_filters_by_search(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create([
            'project_id' => $project->id,
            'title' => 'TypeError: the id must be an int',
        ]);
        Issue::factory()->create([
            'project_id' => $project->id,
            'title' => 'ValidationException: the email is required',
        ]);

        $response = $this->getJson('/api/glitchvy/issues?search=TypeError');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertStringContainsString('TypeError', $response->json('data.0.title'));
    }

    public function test_index_does_not_treat_the_search_wildcards_as_wildcards(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create([
            'project_id' => $project->id,
            'title' => 'TypeError: the id must be an int',
        ]);
        Issue::factory()->create([
            'project_id' => $project->id,
            'title' => 'ValidationException: the email is required',
        ]);

        $response = $this->getJson('/api/glitchvy/issues?search=%25');

        $response->assertStatus(200);
        $this->assertCount(0, $response->json('data'));
    }

    public function test_index_filters_by_project(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $first = Project::factory()->create();
        $second = Project::factory()->create();

        Issue::factory()->create(['project_id' => $first->id]);
        Issue::factory()->create(['project_id' => $second->id]);

        $response = $this->getJson('/api/glitchvy/issues?project_id='.$first->id);

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
    }

    public function test_index_sorts_by_the_number_of_events(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create(['project_id' => $project->id, 'event_count' => 2]);
        Issue::factory()->create(['project_id' => $project->id, 'event_count' => 30]);

        $response = $this->getJson('/api/glitchvy/issues?sort=count');

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
        $this->assertEquals(30, $response->json('data.0.count'));
    }

    public function test_index_sorts_by_the_affected_users(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create(['project_id' => $project->id, 'users_affected' => 1]);
        Issue::factory()->create(['project_id' => $project->id, 'users_affected' => 12]);

        $response = $this->getJson('/api/glitchvy/issues?sort=users_affected');

        $response->assertStatus(200);
        $this->assertEquals(12, $response->json('data.0.users_affected'));
    }

    public function test_index_ignores_an_unknown_sort(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        Issue::factory()->create(['project_id' => $project->id]);

        $this->getJson('/api/glitchvy/issues?sort=;drop table issues')->assertStatus(200);
    }

    public function test_show_returns_the_issue_with_its_latest_events(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        $issue = Issue::factory()->create(['project_id' => $project->id]);

        ErrorReport::factory()->count(2)->create([
            'project_id' => $project->id,
            'issue_id' => $issue->id,
        ]);

        $response = $this->getJson('/api/glitchvy/issues/'.$issue->id);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'id',
            'title',
            'count',
            'users_affected',
            'events' => [['id', 'message']],
            'events_truncated',
        ]);
        $this->assertCount(2, $response->json('events'));
    }

    public function test_show_hides_an_issue_of_a_project_the_admin_does_not_own(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($other);

        $foreign = Project::factory()->create(['user_id' => $owner->id]);
        $issue = Issue::factory()->create(['project_id' => $foreign->id]);

        $this->getJson('/api/glitchvy/issues/'.$issue->id)->assertStatus(404);
    }

    public function test_the_event_detail_shows_the_status_of_its_issue(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        $issue = Issue::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
        ]);
        $event = ErrorReport::factory()->create([
            'project_id' => $project->id,
            'issue_id' => $issue->id,
        ]);

        $response = $this->getJson('/api/glitchvy/errors/'.$event->id);

        $response->assertStatus(200);
        $this->assertEquals($issue->id, $response->json('issue_id'));
        $this->assertEquals('in_progress', $response->json('issue_status'));
    }

    public function test_update_status_changes_the_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        $issue = Issue::factory()->create(['project_id' => $project->id, 'status' => 'open']);

        $response = $this->patchJson('/api/glitchvy/issues/'.$issue->id.'/status', [
            'status' => 'in_progress',
        ]);

        $response->assertStatus(200);
        $this->assertEquals('in_progress', $response->json('status'));
        $this->assertEquals('in_progress', $issue->fresh()->status);
        // The project travels with the answer: the SPA replaces the
        // issue of its list with it, and the name of the project has to
        // survive that.
        $this->assertEquals($project->id, $response->json('project.id'));
    }

    public function test_update_status_accepts_the_archived_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        $issue = Issue::factory()->create(['project_id' => $project->id]);

        $response = $this->patchJson('/api/glitchvy/issues/'.$issue->id.'/status', [
            'status' => 'archived',
        ]);

        $response->assertStatus(200);
        $this->assertEquals('archived', $issue->fresh()->status);
    }

    public function test_update_status_rejects_an_unknown_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $project = Project::factory()->create();
        $issue = Issue::factory()->create(['project_id' => $project->id]);

        $this->patchJson('/api/glitchvy/issues/'.$issue->id.'/status', [
            'status' => 'whatever',
        ])->assertStatus(422);

        $this->assertEquals('open', $issue->fresh()->status);
    }

    public function test_update_status_hides_an_issue_of_a_project_the_admin_does_not_own(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Sanctum::actingAs($other);

        $foreign = Project::factory()->create(['user_id' => $owner->id]);
        $issue = Issue::factory()->create(['project_id' => $foreign->id, 'status' => 'open']);

        $this->patchJson('/api/glitchvy/issues/'.$issue->id.'/status', [
            'status' => 'resolved',
        ])->assertStatus(404);

        $this->assertEquals('open', $issue->fresh()->status);
    }
}
