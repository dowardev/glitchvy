<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2024 dowardev <dowardev@gmail.com>

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\ErrorReport;
use App\Models\Project;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class IngestControllerTest extends \Tests\TestCase
{
    public function test_valid_payload_creates_error_report(): void
    {
        $project = Project::factory()->create();
        $plainKey = 'gv_'.Str::random(40);
        $hash = Hash::make($plainKey);
        $prefix = substr($plainKey, 0, 8);

        ApiKey::create([
            'project_id' => $project->id,
            'name' => 'Test Key',
            'key_hash' => $hash,
            'key_prefix' => $prefix,
        ]);

        $payload = [
            'event_id' => Str::uuid()->toString(),
            'app_version' => '1.0.0',
            'environment' => 'production',
            'platform' => 'web',
            'route' => '/api/users',
            'user_agent' => 'Mozilla/5.0',
            'level' => 'error',
            'error_name' => 'ValidationException',
            'error_message' => 'The email field is required.',
            'error_type' => 'ValidationError',
            'error_stack' => 'Stack trace here...',
            'entity_type' => 'user',
            'entity_id' => 123,
            'operation' => 'create',
            'tags' => ['api' => 'validation'],
            'data' => ['field' => 'email'],
            'user_id' => 456,
            'user_payload' => ['id' => 456, 'email' => 'test@example.com'],
            'breadcrumbs' => [
                ['type' => 'navigation', 'data' => ['to' => '/users']],
            ],
        ];

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', $payload);

        $response->assertStatus(201);
        $response->assertJsonStructure(['id', 'event_id']);

        $this->assertDatabaseHas('error_reports', [
            'project_id' => $project->id,
            'error_name' => 'ValidationException',
            'environment' => 'production',
        ]);
    }

    public function test_invalid_payload_returns_422(): void
    {
        $project = Project::factory()->create();
        $plainKey = 'gv_'.Str::random(40);
        $hash = Hash::make($plainKey);
        $prefix = substr($plainKey, 0, 8);

        ApiKey::create([
            'project_id' => $project->id,
            'name' => 'Test Key',
            'key_hash' => $hash,
            'key_prefix' => $prefix,
        ]);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => '',
            'error_name' => '',
            'error_message' => '',
        ]);

        $response->assertStatus(422);
    }

    public function test_tags_as_an_object_are_stored(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'tags' => ['source' => 'console.error', 'area' => 'billing'],
        ]);

        $response->assertStatus(201);

        $report = ErrorReport::where('project_id', $project->id)->firstOrFail();
        $this->assertSame(['source' => 'console.error', 'area' => 'billing'], $report->tags);
    }

    public function test_tags_as_a_list_are_rejected(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'tags' => ['api', 'validation'],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('tags');
        $this->assertStringContainsString(
            'object of string values',
            (string) $response->json('errors.tags.0')
        );

        $this->assertDatabaseCount('error_reports', 0);
    }

    public function test_tags_with_non_string_values_are_rejected(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'tags' => ['count' => 3],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('tags');
    }

    public function test_free_form_columns_are_scrubbed_server_side(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'data' => [
                'password' => 'hunter2',
                'nested' => ['api_key' => 'k', 'note' => 'ok'],
                'headers' => ['Authorization' => 'Bearer abc.def', 'X-Custom' => 'ok'],
                'msg' => 'failed with Bearer eyJhbGciOiJIUzI1NiJ9.abc+/def==',
                'leak' => 'request failed: Bearer abcdefgh',
                'delimited' => 'request failed (Bearer abcdefgh)',
                'prose' => 'the bearer was a friend',
                'shortProse' => 'request failed: Bearer token',
                'count' => 3,
            ],
            'user_payload' => ['id' => 1, 'email' => 'a@b.c', 'token' => 't'],
            'breadcrumbs' => [
                ['message' => 'x', 'data' => ['secret' => 's', 'to' => '/users']],
            ],
        ]);

        $response->assertStatus(201);

        $report = ErrorReport::where('project_id', $project->id)->firstOrFail();

        $this->assertSame('[REDACTED]', $report->data['password']);
        $this->assertSame('[REDACTED]', $report->data['nested']['api_key']);
        $this->assertSame('ok', $report->data['nested']['note']);
        $this->assertSame('[REDACTED]', $report->data['headers']['Authorization']);
        $this->assertSame('ok', $report->data['headers']['X-Custom']);
        $this->assertSame('failed with Bearer [REDACTED]', $report->data['msg']);
        $this->assertSame('request failed: Bearer [REDACTED]', $report->data['leak']);
        $this->assertSame('request failed (Bearer [REDACTED])', $report->data['delimited']);
        $this->assertSame('the bearer was a friend', $report->data['prose']);
        $this->assertSame('request failed: Bearer token', $report->data['shortProse']);
        $this->assertSame(3, $report->data['count']);

        $this->assertSame('[REDACTED]', $report->user_payload['token']);
        $this->assertSame('a@b.c', $report->user_payload['email']);
        $this->assertSame(1, $report->user_payload['id']);

        $this->assertSame('[REDACTED]', $report->breadcrumbs[0]['data']['secret']);
        $this->assertSame('/users', $report->breadcrumbs[0]['data']['to']);
        $this->assertSame('x', $report->breadcrumbs[0]['message']);

        $stored = json_encode([$report->data, $report->user_payload, $report->breadcrumbs]);
        $this->assertStringNotContainsString('hunter2', (string) $stored);
    }

    public function test_deeply_nested_free_form_columns_keep_their_shape(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $deep = 'leaf';
        for ($i = 0; $i < 40; $i++) {
            $deep = ['n' => $deep];
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'data' => ['deep' => $deep],
        ]);

        $response->assertStatus(201);

        $report = ErrorReport::where('project_id', $project->id)->firstOrFail();
        $stored = $report->data['deep'];
        // The subtree is masked, but the column keeps the shape the client
        // sent: an object stays an object, it does not become a string.
        $this->assertIsArray($stored);
        $this->assertArrayHasKey('n', $stored);
        $this->assertIsArray($stored['n']);
        $this->assertStringNotContainsString('leaf', (string) json_encode($stored));
    }

    public function test_deeply_nested_free_form_columns_keep_every_level_below_the_depth_limit(): void
    {
        [$project, $plainKey] = $this->createProjectWithKey();

        $depth = 40;
        $deep = 'leaf';
        for ($i = 0; $i < $depth; $i++) {
            $deep = ['n' => $deep];
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$plainKey,
        ])->postJson('/api/glitchvy/errors', [
            'environment' => 'production',
            'error_name' => 'TestError',
            'error_message' => 'Test message',
            'data' => ['deep' => $deep],
        ]);

        $response->assertStatus(201);

        $report = ErrorReport::where('project_id', $project->id)->firstOrFail();
        $stored = $report->data['deep'];

        // Below the depth limit the subtree is masked leaf by leaf: every
        // level keeps its shape instead of collapsing into an empty array.
        for ($i = 0; $i < $depth; $i++) {
            $this->assertIsArray($stored, "level {$i} is not an array");
            $this->assertArrayHasKey('n', $stored, "level {$i} lost its key");
            $stored = $stored['n'];
        }

        // The leaf value itself is masked, never stored verbatim.
        $this->assertSame('[REDACTED]', $stored);
    }

    /**
     * Create a project with an API key and return both.
     */
    private function createProjectWithKey(): array
    {
        $project = Project::factory()->create();
        $plainKey = 'gv_'.Str::random(40);

        ApiKey::create([
            'project_id' => $project->id,
            'name' => 'Test Key',
            'key_hash' => Hash::make($plainKey),
            'key_prefix' => substr($plainKey, 0, 8),
        ]);

        return [$project, $plainKey];
    }
};