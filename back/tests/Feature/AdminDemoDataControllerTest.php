<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class AdminDemoDataControllerTest extends \Tests\TestCase
{
    public function test_it_seeds_the_demo_data_of_the_authenticated_admin(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/demo-data');

        $response->assertStatus(201);
        $response->assertJsonStructure([
            'project' => ['id', 'name', 'slug'],
            'issues',
            'events',
        ]);

        $this->assertSame(7, $response->json('issues'));
        $this->assertSame(100, $response->json('events'));

        $project = Project::where('user_id', $user->id)->firstOrFail();

        $this->assertSame('Demo App', $project->name);
        $this->assertSame(7, Issue::where('project_id', $project->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $project->id)->count());
    }

    public function test_the_seeded_issues_are_visible_to_the_admin(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $response = $this->getJson('/api/glitchvy/issues');

        $response->assertStatus(200);
        $this->assertCount(7, $response->json('data'));
    }

    public function test_seeding_twice_does_not_duplicate_the_data(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/demo-data')->assertStatus(201);
        $response = $this->postJson('/api/demo-data');

        $response->assertStatus(201);
        $this->assertSame(7, $response->json('issues'));
        $this->assertSame(100, $response->json('events'));

        $project = Project::where('user_id', $user->id)->firstOrFail();

        $this->assertSame(1, Project::where('user_id', $user->id)->count());
        $this->assertSame(7, Issue::where('project_id', $project->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $project->id)->count());
    }

    public function test_it_does_not_touch_the_data_of_the_other_projects_of_the_admin(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $other = Project::factory()->create(['user_id' => $user->id]);
        Issue::factory()->create(['project_id' => $other->id]);
        ErrorReport::factory()->create(['project_id' => $other->id]);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $this->assertSame(1, Issue::where('project_id', $other->id)->count());
        $this->assertSame(1, ErrorReport::where('project_id', $other->id)->count());
    }

    public function test_it_refuses_an_unauthenticated_request(): void
    {
        $this->postJson('/api/demo-data')->assertStatus(401);
    }

    public function test_two_admins_seed_their_own_demo_data_without_colliding(): void
    {
        $first = User::factory()->create();
        Sanctum::actingAs($first);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $second = User::factory()->create();
        Sanctum::actingAs($second);

        $response = $this->postJson('/api/demo-data');

        $response->assertStatus(201);
        $this->assertSame(7, $response->json('issues'));
        $this->assertSame(100, $response->json('events'));

        $firstProject = Project::where('user_id', $first->id)->firstOrFail();
        $secondProject = Project::where('user_id', $second->id)->firstOrFail();

        $this->assertSame(7, Issue::where('project_id', $firstProject->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $firstProject->id)->count());
        $this->assertSame(7, Issue::where('project_id', $secondProject->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $secondProject->id)->count());

        // The event id is unique in the whole table, so the demo of one
        // admin cannot reuse the event id of the demo of another one.
        $firstEventIds = ErrorReport::where('project_id', $firstProject->id)->pluck('event_id');
        $secondEventIds = ErrorReport::where('project_id', $secondProject->id)->pluck('event_id');

        $this->assertEmpty($firstEventIds->intersect($secondEventIds)->all());
    }

    public function test_it_refuses_to_seed_in_production(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // The environment is read from the configuration, so the test
        // simulates the production without changing the environment of
        // the process: the test suite runs in the testing environment
        // and the migrations of the next test need it.
        config(['app.env' => 'production']);

        $this->postJson('/api/demo-data')->assertStatus(403);

        $this->assertSame(0, Project::where('user_id', $user->id)->count());
    }

    public function test_it_seeds_the_demo_data_when_the_environment_allows_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        config(['app.env' => 'production', 'glitchvy.demo_data_enabled' => true]);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $this->assertSame(1, Project::where('user_id', $user->id)->count());
    }
}
