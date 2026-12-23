<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Database\Seeders;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Support\DemoPasswordSource;
use App\Support\IngestService;
use App\Support\IssueResolver;
use Illuminate\Database\Seeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Seeds a demo project with realistic error data.
 *
 * The data is not random noise: every group of events fails the same
 * way, with a stack trace of a real runtime, so the grouping of
 * #34 has something to group. The demo is what a human needs to see
 * the product working: a list of issues with their counters, their
 * affected users and their recent events.
 *
 * The seeder is idempotent: it wipes the data of the demo project and
 * builds it again, so it can be run as many times as needed without
 * counting the same event twice.
 *
 * The demo credentials are not a secret: they are a local sandbox
 * account. The password can be changed with the GLITCHVY_DEMO_PASSWORD
 * environment variable or with the --password option of the
 * glitchvy:demo-data command.
 */
class DemoIssueDataSeeder extends Seeder
{
    /**
     * The admin that owns the demo project and logs into the SPA.
     */
    public const ADMIN_EMAIL = 'demo@glitchvy.test';

    /**
     * The password of the demo admin, when the environment does not
     * choose another one.
     */
    public const DEFAULT_PASSWORD = 'demo1234';

    /**
     * The slug of the demo project.
     */
    public const PROJECT_SLUG = 'demo-app';

    /**
     * The name of the demo project.
     */
    public const PROJECT_NAME = 'Demo App';

    /**
     * The password of the demo admin.
     */
    private string $password;

    /**
     * Where the password came from: option, environment or default.
     */
    private DemoPasswordSource $passwordSource = DemoPasswordSource::Default;

    /**
     * The slug of the legacy project that the operator named, if any.
     */
    private ?string $legacyAdoptionSlug = null;

    public function __construct()
    {
        $this->password = $this->resolvePassword();
    }

    /**
     * Choose the password of the demo admin.
     */
    public function withPassword(string $password): self
    {
        $this->password = $password;
        $this->passwordSource = DemoPasswordSource::Option;

        return $this;
    }

    /**
     * Where the password of the demo admin comes from.
     *
     * The report of the command uses it to say where the password of
     * the demo account is, without publishing the password itself.
     */
    public function passwordSource(): DemoPasswordSource
    {
        return $this->passwordSource;
    }

    /**
     * The demo project of the versions before the marker, named by the
     * operator.
     *
     * The adoption is an explicit act: the data of the demo can be
     * forged by anybody who can ingest an event, so it does not prove
     * that a project is the demo, and the command never adopts one on
     * its own. The operator names the project, and only then it is
     * adopted.
     */
    public function withLegacyAdoption(?string $slug): self
    {
        $this->legacyAdoptionSlug = $slug;

        return $this;
    }

    /**
     * The password of the demo admin, and where it came from.
     *
     * The environment is read from the real process environment and
     * from the environment file, so the password can be chosen in
     * either place. The default is the last resort: it is published,
     * so the command says so when it is the one in use.
     */
    private function resolvePassword(): string
    {
        $fromProcess = getenv('GLITCHVY_DEMO_PASSWORD');

        if (is_string($fromProcess) && $fromProcess !== '') {
            $this->passwordSource = DemoPasswordSource::Environment;

            return $fromProcess;
        }

        $fromEnvironment = env('GLITCHVY_DEMO_PASSWORD');

        if (is_string($fromEnvironment) && $fromEnvironment !== '') {
            $this->passwordSource = DemoPasswordSource::Environment;

            return $fromEnvironment;
        }

        return self::DEFAULT_PASSWORD;
    }

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->guard();

        // The whole command is one unit of work: the account, the
        // project, the wipe and the rebuild happen inside one
        // transaction, so a failure in the middle of the build
        // leaves the database exactly as it was.
        $summary = DB::transaction(function (): array {
            $admin = $this->admin();

            $project = $this->project($admin);

            return $this->seedInto($project);
        });

        // The summary is printed after the transaction, so the demo
        // never announces data that was rolled back.
        $this->report($summary);
    }

    /**
     * Seed the demo data of a project that the caller owns.
     *
     * This is the path of the demo data of the admin SPA: the project
     * belongs to the admin that is logged in, the wipe and the rebuild
     * happen in one transaction and the events go through the same
     * ingest of the SDK, so the demo is grouped by the real
     * fingerprint and not by hand.
     *
     * @return array{issues: int, events: int, project: string}
     */
    public function seedInto(Project $project): array
    {
        // The wipe is the destructive part of the demo, so the marker
        // is its condition: a project that is not marked as demo is
        // refused before a single row is deleted. The demo only
        // destroys the data of a project that it owns.
        if (! $project->is_demo) {
            throw new RuntimeException(sprintf(
                'The project "%s" is not marked as demo, so its data was not touched.',
                $project->slug,
            ));
        }

        return DB::transaction(function () use ($project): array {
            $this->wipe($project);

            return $this->build($project);
        });
    }

    /**
     * The demo project of an admin.
     *
     * The demo project is a project of its own: the data of the other
     * projects of the admin is never touched by the demo. It is
     * recognized by the marker that it carries, not by its slug, so an
     * admin that has a project with the slug of the demo keeps that
     * project and its data.
     */
    public function projectFor(User $user): Project
    {
        // The slugs are deterministic: the demo of an admin is one
        // project, and the plain slug of the demo account is free.
        return $this->demoProjectFor($user, [
            self::PROJECT_SLUG.'-'.$user->id,
            self::PROJECT_SLUG.'-'.$user->id.'-demo',
        ]);
    }

    /**
     * The demo project of an admin, marked as demo: the one that
     * already carries the marker, or a new one.
     *
     * @param  array<int, string>  $candidates
     */
    private function demoProjectFor(User $user, array $candidates): Project
    {
        $marked = Project::where('user_id', $user->id)
            ->where('is_demo', true)
            ->first();

        if ($marked !== null) {
            return $marked;
        }

        return $this->createDemoProject($user, $candidates);
    }

    /**
     * Adopt the demo project of the versions before the marker, the
     * one that the operator named.
     *
     * The data of the demo is the guard of the adoption: a project
     * that does not own it is not the demo, so it is not adopted and
     * its data is not touched.
     */
    public function adoptLegacyDemoProject(User $user, string $slug): Project
    {
        $project = Project::where('user_id', $user->id)->where('slug', $slug)->first();

        if ($project === null) {
            throw new RuntimeException(sprintf(
                'The project "%s" does not exist for the demo account, so it was not adopted and no data was touched.',
                $slug,
            ));
        }

        if (! $this->ownsDemoEvents($project)) {
            throw new RuntimeException(sprintf(
                'The project "%s" does not own the data of the demo, so it was not adopted and its data was not touched.',
                $slug,
            ));
        }

        $project->is_demo = true;
        $project->save();

        return $project;
    }

    /**
     * Whether a project proves that it is the demo project: it owns
     * every event of the demo, in one of the two formats.
     */
    private function ownsDemoEvents(Project $project): bool
    {
        foreach ([$project->slug, null] as $slug) {
            $ids = [];

            foreach (self::shapes() as $shape) {
                for ($index = 0; $index < (int) $shape['count']; $index++) {
                    $ids[] = self::eventIdFor($slug, $shape['key'], $index);
                }
            }

            if (ErrorReport::where('project_id', $project->id)->whereIn('event_id', $ids)->count() === count($ids)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create the demo project of an admin, marked as demo.
     *
     * The slugs are deterministic, so two concurrent requests for the
     * same admin compete for the same one: the database refuses the
     * second insert and the winner of the slug is reused.
     *
     * @param  array<int, string>  $candidates
     */
    private function createDemoProject(User $user, array $candidates): Project
    {
        foreach ($candidates as $slug) {
            $taken = Project::where('slug', $slug)->first();

            if ($taken !== null) {
                if ((int) $taken->user_id === (int) $user->id && $taken->is_demo) {
                    return $taken;
                }

                continue;
            }

            try {
                $project = new Project([
                    'name' => self::PROJECT_NAME,
                    'slug' => $slug,
                    'user_id' => $user->id,
                ]);

                $project->is_demo = true;
                $project->save();

                return $project;
            } catch (UniqueConstraintViolationException) {
                // Lost the race against a concurrent insert that took
                // this slug: the project that won is reused.
                $winner = Project::where('slug', $slug)->where('user_id', $user->id)->where('is_demo', true)->first();

                if ($winner !== null) {
                    return $winner;
                }
            }

        }

        throw new RuntimeException(sprintf(
            'The demo project of the admin "%s" could not be created, because every slug it can use was taken.',
            $user->email,
        ));
    }

    /**
     * Tell what the demo did.
     *
     * @param  array{issues: int, events: int, project: string}  $summary
     */
    private function report(array $summary): void
    {
        $this->command?->info(sprintf(
            'Demo data ready: %d issues and %d events in the project "%s".',
            $summary['issues'],
            $summary['events'],
            $summary['project'],
        ));
        $this->command?->info(sprintf(
            'Login in the SPA with %s.',
            self::ADMIN_EMAIL,
        ));

        if ($this->passwordSource === DemoPasswordSource::Default) {
            $this->command?->warn(
                'The demo account uses the default password published in back/README.md. Use --password to choose another one.'
            );
        }
    }

    /**
     * Refuse to seed the demo when the demo names belong to somebody
     * else.
     *
     * The demo project and the demo account are recognized by the
     * owner of the project: when the project belongs to another
     * account, the demo is not seeded, because the rebuild would
     * destroy the data of a project that is not the demo one.
     */
    private function guard(): void
    {
        $user = User::where('email', self::ADMIN_EMAIL)->first();
        $project = Project::where('slug', self::PROJECT_SLUG)->first();

        if ($project !== null && ($user === null || $project->user_id !== $user->id)) {
            throw new RuntimeException(sprintf(
                'A project with the slug "%s" already exists and belongs to another owner. The demo data was not seeded, to avoid destroying its data.',
                self::PROJECT_SLUG,
            ));
        }

        if ($user !== null && $project === null && $this->legacyAdoptionSlug === null) {
            throw new RuntimeException(sprintf(
                'The account "%s" already exists and does not own the demo project. The demo data was not seeded, to avoid overwriting an account that is not the demo one.',
                self::ADMIN_EMAIL,
            ));
        }
    }

    /**
     * Build the events and the issues of the demo project.
     *
     * @return array{issues: int, events: int, project: string}
     */
    private function build(Project $project): array
    {
        $ingest = app(IngestService::class);

        $events = 0;
        $issues = [];

        foreach (self::shapes() as $shape) {
            $issue = null;

            foreach ($this->eventsOf($project, $shape) as $event) {
                // The event goes through the same ingest of the SDK, so
                // the demo is stored, deduplicated and grouped by the
                // real fingerprint.
                $result = $ingest->ingest($project, $this->payloadOf($shape, $event));

                // A conflict means the event id is already in use by
                // another project. The demo does not have an answer for
                // that, and it must not write the demo with half of its
                // events, so the transaction is rolled back with a
                // message that says what happened.
                if ($result->report === null) {
                    throw new RuntimeException(sprintf(
                        'The event id "%s" of the demo data is already in use by another project. The demo data was not seeded.',
                        $result->eventId,
                    ));
                }

                $report = $result->report;

                // The date of the event is written directly: it describes when
                // the failure happened, not when the demo was seeded.
                DB::table('error_reports')->where('id', $report->id)->update([
                    'created_at' => $event['at'],
                    'updated_at' => $event['at'],
                ]);

                $report->created_at = $event['at'];
                $report->updated_at = $event['at'];

                $issue = $result->issue ?? $issue;

                $events++;
            }

            if ($issue === null) {
                continue;
            }

            // The rebuild puts the counters, the level and the dates of
            // the issue exactly where the events say they are.
            app(IssueResolver::class)->rebuild($issue);

            if ($shape['status'] !== 'open') {
                DB::table('issues')->where('id', $issue->id)->update([
                    'status' => $shape['status'],
                    'updated_at' => now(),
                ]);
            }

            $issues[] = $issue->fresh();
        }

        return [
            'issues' => count($issues),
            'events' => $events,
            'project' => $project->name,
        ];
    }

    /**
     * The payload of one event of a shape.
     *
     * It is the payload of an event of an SDK: the same fields, with
     * the same names, so the demo travels the same path as a real
     * event.
     *
     * @param  array<string, mixed>  $shape
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function payloadOf(array $shape, array $event): array
    {
        return [
            'event_id' => $event['event_id'],
            'app_version' => $event['app_version'],
            'environment' => $event['environment'],
            'platform' => $shape['platform'] ?? 'web',
            'route' => $event['route'],
            'user_agent' => $shape['user_agent'] ?? 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            'level' => $event['level'],
            'error_name' => $shape['name'],
            'error_message' => $event['message'],
            'error_type' => $shape['type'],
            'error_stack' => $shape['stack'] ?? null,
            'entity_type' => $shape['entity_type'] ?? null,
            'entity_id' => $event['user_id'],
            'operation' => $shape['operation'] ?? null,
            'tags' => $shape['tags'] ?? ['backend'],
            'data' => ['request_id' => $event['event_id']],
            'user_id' => $event['user_id'],
            'user_payload' => ['id' => $event['user_id'], 'email' => 'user'.$event['user_id'].'@example.com'],
            'breadcrumbs' => [
                ['type' => 'navigation', 'data' => ['from' => '/dashboard', 'to' => $event['route']]],
            ],
        ];
    }

    /**
     * The admin that owns the demo project.
     */
    private function admin(): User
    {
        $user = User::where('email', self::ADMIN_EMAIL)->first();

        if ($user === null) {
            return User::create([
                'name' => 'Demo Admin',
                'email' => self::ADMIN_EMAIL,
                'password' => Hash::make($this->password),
            ]);
        }

        $user->forceFill(['password' => Hash::make($this->password)])->save();

        return $user;
    }

    /**
     * The demo project, owned by the demo admin.
     */
    private function project(User $admin): Project
    {
        // The adoption of a project of the versions before the marker
        // is the act of the operator, who names it: nothing is adopted
        // without that name.
        if ($this->legacyAdoptionSlug !== null) {
            return $this->adoptLegacyDemoProject($admin, $this->legacyAdoptionSlug);
        }

        // The plain slug is the one of the demo account, so the
        // command keeps publishing it.
        return $this->demoProjectFor($admin, [
            self::PROJECT_SLUG,
            self::PROJECT_SLUG.'-'.$admin->id,
        ]);
    }

    /**
     * Remove the data of the demo project.
     *
     * Only the rows of the demo project are removed: the rest of the
     * database is not touched. The rows are removed for good and not
     * soft deleted, because the event id of a soft deleted event still
     * holds its place in the unique index.
     */
    private function wipe(Project $project): void
    {
        $issueIds = Issue::withTrashed()
            ->where('project_id', $project->id)
            ->pluck('id');

        DB::table('issue_users')->whereIn('issue_id', $issueIds)->delete();

        ErrorReport::withTrashed()
            ->where('project_id', $project->id)
            ->forceDelete();

        Issue::withTrashed()
            ->where('project_id', $project->id)
            ->forceDelete();
    }

    /**
     * The events of a shape.
     *
     * The events are ordered from the oldest to the newest, so the id
     * of the event and its date agree: the issue points at the event
     * that really is the latest one.
     *
     * @return array<int, array<string, mixed>>
     */
    private function eventsOf(Project $project, array $shape): array
    {
        $events = [];
        $now = now();

        $count = (int) $shape['count'];
        $span = (int) $shape['span_hours'] * 3600;
        $versions = $shape['versions'] ?? ['2.4.1'];

        for ($index = 0; $index < $count; $index++) {
            // The oldest event is the one farthest in the past.
            $offset = (int) round($span * (($count - $index) / $count));
            $at = $now->copy()->subSeconds($offset);

            $level = $shape['level'];
            if ($index === $count - 1 && isset($shape['last_level'])) {
                $level = $shape['last_level'];
            }

            $events[] = [
                'event_id' => self::eventIdFor($project->slug, $shape['key'], $index),
                'at' => $at,
                'user_id' => ($index % (int) $shape['users']) + 1,
                'level' => $level,
                'app_version' => $versions[$index % count($versions)],
                'environment' => $index % 5 === 0 ? 'staging' : ($shape['environment'] ?? 'production'),
                'route' => $this->routeOf($shape, $index),
                'message' => $this->messageOf($shape, $index),
            ];
        }

        return $events;
    }

    /**
     * The message of an event.
     *
     * The message of some shapes carries the values that change on
     * every request (an id, a duration, an address). The grouping
     * replaces them with a placeholder, so the events keep belonging
     * to the same issue.
     */
    private function messageOf(array $shape, int $index): string
    {
        $message = $shape['message'];

        if (! isset($shape['message_template'])) {
            return $message;
        }

        return sprintf($shape['message_template'], $index + 1);
    }

    /**
     * The route of an event.
     */
    private function routeOf(array $shape, int $index): string
    {
        $route = $shape['route'] ?? '/';

        if (! str_contains($route, '{')) {
            return $route;
        }

        return str_replace('{id}', (string) (100 + $index), $route);
    }

    /**
     * A deterministic event id.
     *
     * The id is built from the project, the shape and the index of the
     * event, so the same seed always produces the same ids and the
     * unique index of the event id holds.
     *
     * The project is part of the id because the event id is unique in
     * the whole table, not only inside a project: the demo of one admin
     * cannot reuse the event id of the demo of another one. The slug of
     * the project is used, and not its id, because the slug is known
     * before the project is created and because it does not change when
     * the demo is seeded again.
     *
     * A null slug builds the id of the versions before the marker: the
     * baseline demo did not name the project in the id.
     */
    public static function eventIdFor(?string $projectSlug, string $shapeKey, int $index): string
    {
        $hash = sha1('glitchvy-demo-'.($projectSlug === null ? '' : $projectSlug.'-').$shapeKey.'-'.$index);

        return sprintf(
            '%s-%s-4%s-8%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 16, 3),
            substr($hash, 19, 12),
        );
    }

    /**
     * The keys of the shapes of failure of the demo.
     *
     * @return array<int, string>
     */
    public static function shapeKeys(): array
    {
        return array_column(self::shapes(), 'key');
    }

    /**
     * The shapes of failure of the demo.
     *
     * Every shape is a different problem of a fictional shop, with
     * the stack trace of the runtime that produced it. The events of
     * a shape share the same failure, so they become one issue.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function shapes(): array
    {
        return [
            [
                'key' => 'type-error',
                'name' => 'TypeError',
                'type' => 'TypeError',
                'message' => "Cannot read properties of null (reading 'id')",
                'stack' => implode("\n", [
                    'at loadOrder (/app/resources/js/pages/Orders.vue:42:17)',
                    'at Object.fetchOrder (/app/resources/js/stores/orders.js:88:9)',
                    'at onMounted (/app/resources/js/pages/Orders.vue:120:5)',
                ]),
                'level' => 'error',
                'count' => 24,
                'users' => 9,
                'span_hours' => 120,
                'status' => 'in_progress',
                'route' => '/orders/{id}',
                'entity_type' => 'order',
                'operation' => 'read',
                'tags' => ['frontend'],
                'platform' => 'web',
                'versions' => ['2.3.9', '2.4.0', '2.4.1'],
            ],
            [
                'key' => 'query-exception',
                'name' => 'QueryException',
                'type' => 'Illuminate\Database\QueryException',
                'message' => "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'shop.orders' doesn't exist (Connection: mysql, SQL: select * from `orders` where `id` = ? limit 1)",
                'stack' => implode("\n", [
                    '#0 /app/Models/Order.php(58): App\Models\Order->scopeActive(PDOStatement)',
                    '#1 /app/Http/Controllers/OrderController.php(31): App\Http\Controllers\OrderController->index(Illuminate\Http\Request)',
                ]),
                'level' => 'error',
                'count' => 9,
                'users' => 5,
                'span_hours' => 240,
                'status' => 'resolved',
                'route' => '/api/orders',
                'entity_type' => 'order',
                'operation' => 'read',
                'tags' => ['api', 'backend'],
                'platform' => 'web',
                'versions' => ['2.3.9'],
            ],
            [
                'key' => 'validation-exception',
                'name' => 'ValidationException',
                'type' => 'Illuminate\Validation\ValidationException',
                'message' => 'The given data was invalid.',
                'stack' => null,
                'level' => 'warning',
                'count' => 41,
                'users' => 33,
                'span_hours' => 72,
                'status' => 'ignored',
                'route' => '/api/checkout',
                'entity_type' => 'order',
                'operation' => 'create',
                'tags' => ['api'],
                'platform' => 'web',
                'versions' => ['2.4.0', '2.4.1'],
            ],
            [
                'key' => 'lock-wait-timeout',
                'name' => 'PDOException',
                'type' => 'PDOException',
                'message' => 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction',
                'stack' => implode("\n", [
                    '#0 /app/Repositories/InventoryRepository.php(74): App\Repositories\InventoryRepository->reserve(Illuminate\Http\Request)',
                    '#1 /app/Http/Controllers/CheckoutController.php(52): App\Http\Controllers\CheckoutController->store(Illuminate\Http\Request)',
                ]),
                'level' => 'error',
                'last_level' => 'critical',
                'count' => 3,
                'users' => 3,
                'span_hours' => 200,
                'status' => 'open',
                'route' => '/api/checkout',
                'entity_type' => 'order',
                'operation' => 'create',
                'tags' => ['backend', 'database'],
                'platform' => 'web',
                'versions' => ['2.4.1'],
            ],
            [
                'key' => 'http-client-timeout',
                'name' => 'HttpClientException',
                'type' => 'HttpClientException',
                'message' => 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received',
                'message_template' => 'cURL error 28: Operation timed out after %d milliseconds with 0 bytes received',
                'stack' => null,
                'level' => 'error',
                'count' => 12,
                'users' => 12,
                'span_hours' => 96,
                'status' => 'open',
                'route' => '/api/shipping/quote',
                'entity_type' => null,
                'operation' => 'read',
                'tags' => ['api'],
                'platform' => 'web',
                'versions' => ['2.4.0', '2.4.1'],
            ],
            [
                'key' => 'go-index-out-of-range',
                'name' => 'runtime error',
                'type' => 'runtime error',
                'message' => 'index out of range [3] with length 2',
                'stack' => implode("\n", [
                    'main.handler(0x4a1b20)',
                    'runtime.gopanic(0x4a1b20)',
                ]),
                'level' => 'error',
                'count' => 6,
                'users' => 4,
                'span_hours' => 300,
                'status' => 'archived',
                'route' => '/api/pricing/bulk',
                'entity_type' => null,
                'operation' => 'read',
                'tags' => ['api'],
                'platform' => 'desktop',
                'versions' => ['1.9.0'],
            ],
            [
                'key' => 'unauthenticated',
                'name' => 'AuthenticationException',
                'type' => 'AuthenticationException',
                'message' => 'Unauthenticated.',
                'stack' => null,
                'level' => 'warning',
                'count' => 5,
                'users' => 5,
                'span_hours' => 400,
                'status' => 'open',
                'route' => '/api/me',
                'entity_type' => null,
                'operation' => 'read',
                'tags' => ['api'],
                'platform' => 'web',
                'versions' => ['2.3.9', '2.4.0', '2.4.1'],
            ],
        ];
    }
}
