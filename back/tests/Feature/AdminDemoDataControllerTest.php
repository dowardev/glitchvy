<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DemoIssueDataSeeder;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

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

    /**
     * An ordinary project of the admin is never taken over.
     *
     * The demo project is recognized by a marker that lives in the
     * database, not by its slug. An admin that has a project whose
     * slug is the one of the demo keeps its project and its data: the
     * demo lands in a project of its own.
     */
    public function test_it_does_not_touch_an_ordinary_project_of_the_admin_that_uses_the_demo_slug(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $ordinary = Project::factory()->create([
            'name' => 'Demo App',
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG,
            'user_id' => $user->id,
        ]);
        $issue = Issue::factory()->create(['project_id' => $ordinary->id]);
        $event = ErrorReport::factory()->create(['project_id' => $ordinary->id]);

        $this->postJson('/api/demo-data')->assertStatus(201);

        // The data of the ordinary project is intact: the demo never
        // wipes a project that it did not create.
        $this->assertDatabaseHas('issues', ['id' => $issue->id]);
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, Issue::where('project_id', $ordinary->id)->count());
        $this->assertSame(1, ErrorReport::where('project_id', $ordinary->id)->count());

        // The demo landed in a project of its own, marked as demo.
        $demo = Project::where('user_id', $user->id)
            ->where('is_demo', true)
            ->firstOrFail();

        $this->assertNotSame($ordinary->id, $demo->id);
        $this->assertSame(7, Issue::where('project_id', $demo->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $demo->id)->count());
    }

    /**
     * The demo project is created even when its slug is taken.
     *
     * The slug that the demo would use can belong to a project of the
     * admin. The demo does not take it: it creates its own project
     * with another slug, and the project that was already there keeps
     * its data.
     */
    public function test_it_creates_its_own_demo_project_when_the_slug_is_taken(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $taken = Project::factory()->create([
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG.'-'.$user->id,
            'user_id' => $user->id,
        ]);
        $event = ErrorReport::factory()->create(['project_id' => $taken->id]);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, ErrorReport::where('project_id', $taken->id)->count());

        $demo = Project::where('user_id', $user->id)
            ->where('is_demo', true)
            ->firstOrFail();

        $this->assertNotSame($taken->slug, $demo->slug);
        $this->assertSame(100, ErrorReport::where('project_id', $demo->id)->count());
    }

    /**
     * The demo never wipes a project that is not marked as demo.
     *
     * The wipe is the destructive part of the demo, so the marker is
     * the condition of it: a project without the marker is refused
     * before anything is deleted.
     */
    public function test_it_refuses_to_seed_a_project_that_is_not_marked_as_demo(): void
    {
        $user = User::factory()->create();

        $ordinary = Project::factory()->create(['user_id' => $user->id]);
        $issue = Issue::factory()->create(['project_id' => $ordinary->id]);
        $event = ErrorReport::factory()->create(['project_id' => $ordinary->id]);

        try {
            (new DemoIssueDataSeeder)->seedInto($ordinary);

            $this->fail('The demo seeded a project that is not marked as demo.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('demo', $exception->getMessage());
        }

        $this->assertDatabaseHas('issues', ['id' => $issue->id]);
        $this->assertDatabaseHas('error_reports', ['id' => $event->id]);
        $this->assertSame(1, Issue::where('project_id', $ordinary->id)->count());
        $this->assertSame(1, ErrorReport::where('project_id', $ordinary->id)->count());
    }

    /**
     * The marker is internal: the API does not publish it.
     *
     * The marker is the condition of the wipe, not a field of the
     * contract of the project, so the listing of the projects keeps
     * the shape it had.
     */
    public function test_the_demo_project_is_marked_as_demo_and_the_marker_is_not_published(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $demo = Project::where('user_id', $user->id)->firstOrFail();

        $this->assertTrue((bool) $demo->is_demo);

        $projects = $this->getJson('/api/projects');

        $projects->assertStatus(200);

        foreach ($projects->json() as $project) {
            $this->assertArrayNotHasKey('is_demo', $project);
        }
    }

    // The demo never adopts an ordinary project: the proof of the
    // adoption is the whole dataset of the demo, read in the migration.
    public function test_it_does_not_adopt_an_ordinary_project_that_owns_the_event_ids_of_the_demo(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // An ordinary project with one forged event id of the demo.
        $ordinary = Project::factory()->create(['name' => 'Demo App', 'slug' => DemoIssueDataSeeder::PROJECT_SLUG, 'user_id' => $user->id]);
        ErrorReport::factory()->create(['project_id' => $ordinary->id]);
        ErrorReport::factory()->create([
            'project_id' => $ordinary->id,
            'event_id' => DemoIssueDataSeeder::eventIdFor($ordinary->slug, DemoIssueDataSeeder::shapeKeys()[0], 0),
        ]);

        // The demo of the versions before the marker: the request path
        // does not migrate its identity either.
        $legacy = Project::factory()->create(['name' => 'Demo App', 'slug' => DemoIssueDataSeeder::PROJECT_SLUG.'-legacy', 'user_id' => $user->id]);

        foreach (DemoIssueDataSeeder::shapes() as $shape) {
            for ($index = 0; $index < (int) $shape['count']; $index++) {
                ErrorReport::factory()->create(['project_id' => $legacy->id, 'event_id' => DemoIssueDataSeeder::eventIdFor(null, $shape['key'], $index)]);
            }
        }

        $this->postJson('/api/demo-data')->assertStatus(201);

        // Neither project was adopted and both keep their data.
        $this->assertFalse((bool) $ordinary->fresh()->is_demo);
        $this->assertFalse((bool) $legacy->fresh()->is_demo);
        $this->assertSame(2, ErrorReport::where('project_id', $ordinary->id)->count());
        $this->assertSame(100, ErrorReport::where('project_id', $legacy->id)->count());

        $demo = Project::where('user_id', $user->id)->where('is_demo', true)->firstOrFail();

        $this->assertNotSame($ordinary->id, $demo->id);
        $this->assertNotSame($legacy->id, $demo->id);
    }

    /**
     * The slug of the demo of an admin is deterministic: two concurrent
     * requests for the same admin compete for the same one, so the demo
     * of an admin ends up being one project.
     */
    public function test_it_uses_a_deterministic_slug_when_the_first_one_is_taken(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        Project::factory()->create([
            'slug' => DemoIssueDataSeeder::PROJECT_SLUG.'-'.$user->id,
            'user_id' => $user->id,
        ]);

        $this->postJson('/api/demo-data')->assertStatus(201);

        $demo = Project::where('user_id', $user->id)->where('is_demo', true)->firstOrFail();

        $this->assertSame(DemoIssueDataSeeder::PROJECT_SLUG.'-'.$user->id.'-demo', $demo->slug);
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
