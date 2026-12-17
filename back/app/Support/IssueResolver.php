<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Support;

use App\Models\ErrorReport;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * Groups the error reports into issues.
 *
 * The grouping is the layer that turns a stream of events into a list
 * of problems: two events that fail the same way belong to the same
 * issue. The key of the group is the fingerprint, computed by
 * {@see ErrorFingerprint} on the server, so every client groups the
 * same way.
 */
final class IssueResolver
{
    /**
     * The weight of every level, from the least to the most severe.
     *
     * The level of an issue is the highest level of its events: a
     * group that also holds a critical event is a critical group.
     */
    private const LEVEL_WEIGHT = [
        'debug' => 1,
        'info' => 2,
        'warning' => 3,
        'error' => 4,
        'critical' => 5,
    ];

    /**
     * Attach an event to its issue and refresh the counters of the issue.
     *
     * This is the live path of the ingest: the issue is created when it
     * does not exist yet, the counters are incremented and the event is
     * attached to it.
     *
     * It answers null when the issue of the event was deleted: a
     * deleted issue does not take its events back, and the event stays
     * ungrouped instead of feeding a group nobody can see.
     */
    public function resolve(Project $project, ErrorReport $report): ?Issue
    {
        $issue = $this->issueFor($project, $report);

        if ($issue === null) {
            return null;
        }

        // The counters are incremented with an atomic update, so two
        // ingests of the same error at the same time do not lose one
        // of the occurrences.
        DB::table('issues')->where('id', $issue->id)->increment('event_count');

        DB::table('issues')->where('id', $issue->id)->update([
            'last_seen_at' => now(),
            'last_error_report_id' => $report->id,
            'title' => $this->title($report),
            'error_name' => $report->error_name,
            'error_message' => $report->error_message,
            'level' => $this->highestLevel($issue->level, $report->level),
            'updated_at' => now(),
        ]);

        $this->countAffectedUser($issue, $report);

        $this->attach($issue, $report);

        return $issue->fresh();
    }

    /**
     * Find or create the issue of an event, without touching the counters.
     *
     * The backfill uses it: it groups the events that already exist and
     * rebuilds the counters of the touched issues afterwards, so a
     * backfill that runs twice does not count the same event twice.
     *
     * It answers null when the issue of the event was deleted, the
     * same way {@see resolve()} does.
     */
    public function group(ErrorReport $report): ?Issue
    {
        $project = $report->project;

        $issue = $this->issueFor($project, $report);

        if ($issue === null) {
            return null;
        }

        $this->attach($issue, $report);

        return $issue;
    }

    /**
     * Recompute the counters of an issue from its events.
     *
     * Everything is aggregated by the database. The events of an issue
     * are the biggest set of rows of the product (that is what an
     * issue is), so they are never loaded into the memory of the
     * process: only the counters, the latest event and the distinct
     * levels come out of the query.
     */
    public function rebuild(Issue $issue): void
    {
        $events = ErrorReport::query()->where('issue_id', $issue->id);

        $stats = (clone $events)
            ->selectRaw('COUNT(*) as event_count')
            ->selectRaw('COUNT(DISTINCT user_id) as users_affected')
            ->selectRaw('MIN(created_at) as first_seen_at')
            ->selectRaw('MAX(created_at) as last_seen_at')
            ->first();

        $latest = (clone $events)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['id', 'error_name', 'error_message', 'error_stack', 'error_type', 'level']);

        $level = $issue->level;

        foreach ((clone $events)->whereNotNull('level')->distinct()->pluck('level') as $eventLevel) {
            $level = $this->highestLevel($level, $eventLevel);
        }

        DB::table('issues')->where('id', $issue->id)->update([
            'event_count' => (int) ($stats->event_count ?? 0),
            'users_affected' => (int) ($stats->users_affected ?? 0),
            'first_seen_at' => $stats->first_seen_at ?? $issue->first_seen_at,
            'last_seen_at' => $stats->last_seen_at ?? $issue->last_seen_at,
            'last_error_report_id' => $latest?->id,
            'title' => $latest ? $this->title($latest) : $issue->title,
            'error_name' => $latest?->error_name ?? $issue->error_name,
            'error_message' => $latest?->error_message ?? $issue->error_message,
            'level' => $level,
            'updated_at' => now(),
        ]);

        $this->rebuildAffectedUsers($issue);
    }

    /**
     * Find the issue of an event, creating it when it does not exist.
     *
     * The issue is written with an upsert instead of a create and a
     * catch: the write never fails because of the unique constraint
     * (project, fingerprint), which would abort the transaction of the
     * caller on the databases where an error invalidates it.
     *
     * It answers null when a deleted issue already holds that
     * fingerprint. The unique constraint survives the soft delete, so
     * the upsert would write into the deleted row and the events would
     * be counted into a group that no admin can see.
     */
    private function issueFor(Project $project, ErrorReport $report): ?Issue
    {
        $fingerprint = ErrorFingerprint::compute(
            $report->error_name,
            $report->error_message,
            $report->error_stack,
            $report->error_type,
        );

        if ($this->isDeleted($project->id, $fingerprint)) {
            return null;
        }

        $seenAt = $report->created_at ?? now();

        Issue::upsert(
            [[
                'project_id' => $project->id,
                'fingerprint' => $fingerprint,
                'title' => $this->title($report),
                'error_name' => $report->error_name,
                'error_message' => $report->error_message,
                'level' => $report->level ?? 'error',
                'status' => 'open',
                'event_count' => 0,
                'users_affected' => 0,
                'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt,
                'created_at' => $seenAt,
                'updated_at' => now(),
            ]],
            ['project_id', 'fingerprint'],
            ['title', 'error_name', 'error_message', 'updated_at'],
        );

        return Issue::where('project_id', $project->id)
            ->where('fingerprint', $fingerprint)
            ->firstOrFail();
    }

    /**
     * Tell whether a deleted issue already holds that fingerprint.
     */
    private function isDeleted(int $projectId, string $fingerprint): bool
    {
        return Issue::withTrashed()
            ->where('project_id', $projectId)
            ->where('fingerprint', $fingerprint)
            ->whereNotNull('deleted_at')
            ->exists();
    }

    /**
     * Attach an event to its issue.
     */
    private function attach(Issue $issue, ErrorReport $report): void
    {
        // The update goes through the query builder on purpose: it does
        // not touch the timestamps of the event, which describe when it
        // happened.
        DB::table('error_reports')
            ->where('id', $report->id)
            ->update(['issue_id' => $issue->id]);

        $report->issue_id = $issue->id;
    }

    /**
     * Count the user of an event as affected by the issue.
     *
     * The pivot holds one row per distinct user, so a user that hits
     * the same issue ten times is counted once.
     */
    private function countAffectedUser(Issue $issue, ErrorReport $report): void
    {
        if ($report->user_id === null) {
            return;
        }

        $inserted = DB::table('issue_users')->insertOrIgnore([
            'issue_id' => $issue->id,
            'user_id' => $report->user_id,
        ]);

        if ($inserted > 0) {
            DB::table('issues')->where('id', $issue->id)->increment('users_affected');
        }
    }

    /**
     * Rebuild the pivot of the affected users of an issue.
     *
     * The pivot is written in batches, so an issue with a lot of
     * affected users does not build one huge statement.
     */
    private function rebuildAffectedUsers(Issue $issue): void
    {
        DB::table('issue_users')->where('issue_id', $issue->id)->delete();

        $userIds = ErrorReport::where('issue_id', $issue->id)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        foreach ($userIds->chunk(500) as $batch) {
            DB::table('issue_users')->insert(
                $batch->map(fn ($userId) => [
                    'issue_id' => $issue->id,
                    'user_id' => $userId,
                ])->all()
            );
        }
    }

    /**
     * Build the title of the issue of an event.
     */
    private function title(ErrorReport $report): string
    {
        return ErrorFingerprint::title(
            $report->error_name,
            $report->error_message,
            $report->error_stack,
            $report->error_type,
        );
    }

    /**
     * Return the most severe of two levels.
     */
    private function highestLevel(?string $current, ?string $candidate): string
    {
        $current = $current ?? 'error';
        $candidate = $candidate ?? 'error';

        $currentWeight = self::LEVEL_WEIGHT[$current] ?? 4;
        $candidateWeight = self::LEVEL_WEIGHT[$candidate] ?? 4;

        return $candidateWeight > $currentWeight ? $candidate : $current;
    }
}
