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
     * attached to it. The three writes and the creation of the issue
     * are one transaction: an interruption cannot leave an issue that
     * counts an event it does not have, nor an event that belongs to
     * no issue.
     *
     * It groups the event, counts it, attaches it and counts the user
     * of the event as affected by the issue. It is the only pipeline
     * of the product: the backfill runs it too.
     *
     * It answers null when the issue of the event was deleted: a
     * deleted issue does not take its events back, and the event stays
     * ungrouped instead of feeding a group nobody can see.
     */
    public function resolve(Project $project, ErrorReport $report): ?Issue
    {
        return DB::transaction(function () use ($project, $report) {
            $issue = $this->issueFor($project, $report);

            if ($issue === null) {
                return null;
            }

            $this->countEvent($issue, $report);

            $this->attach($issue, $report);

            $this->countAffectedUser($issue, $report);

            return $issue->fresh();
        });
    }

    /**
     * Attach an event to its issue and count it.
     *
     * It is the path of the backfill. The event is counted and
     * attached in the same unit of work: the transaction rolls back
     * the count of an event whose attachment fails, so an interrupted
     * run does not leave events attached to an issue whose counters do
     * not know about them, nor counters that count an event nobody can
     * see.
     *
     * It is the same pipeline of the live path, with the project of
     * the event: there is one way to group an event, and the backfill
     * and the ingest cannot drift apart.
     *
     * It answers null when the issue of the event was deleted, the
     * same way {@see resolve()} does.
     */
    public function groupAndCount(ErrorReport $report): ?Issue
    {
        return $this->resolve($report->project, $report);
    }

    /**
     * Count one event in its issue.
     *
     * The counters are incremented with an atomic update, so two
     * ingests of the same error at the same time do not lose one of
     * the occurrences. The level of the issue and its latest event
     * are written with a condition on the stored values, so a
     * concurrent ingest cannot lower the level of the issue nor leave
     * it pointing at an older event.
     */
    private function countEvent(Issue $issue, ErrorReport $report): void
    {
        DB::table('issues')->where('id', $issue->id)->increment('event_count');

        $this->raiseLevel($issue->id, $report->level);

        $this->refreshLatestEvent($issue, $report);
    }

    /**
     * Raise the level of an issue, never lower it.
     *
     * The comparison happens in the database: the update applies only
     * when the stored level is less severe than the level of the
     * event. Two concurrent ingests therefore agree on the most
     * severe level, instead of the last one to write winning.
     */
    private function raiseLevel(int $issueId, ?string $level): void
    {
        $level = $level ?? 'error';
        $weight = self::LEVEL_WEIGHT[$level] ?? self::LEVEL_WEIGHT['error'];

        $lessSevere = [];

        foreach (self::LEVEL_WEIGHT as $name => $currentWeight) {
            if ($currentWeight < $weight) {
                $lessSevere[] = $name;
            }
        }

        DB::table('issues')
            ->where('id', $issueId)
            ->whereIn('level', $lessSevere)
            ->update(['level' => $level, 'updated_at' => now()]);
    }

    /**
     * Point an issue at its latest event.
     *
     * The update applies only when the event is newer than the one
     * the issue points at, so an event that arrives late does not
     * replace a newer one.
     */
    private function refreshLatestEvent(Issue $issue, ErrorReport $report): void
    {
        DB::table('issues')
            ->where('id', $issue->id)
            ->where(function ($query) use ($report) {
                $query->whereNull('last_error_report_id')
                    ->orWhere('last_error_report_id', '<', $report->id);
            })
            ->update([
                'last_error_report_id' => $report->id,
                'last_seen_at' => $report->created_at ?? now(),
                'title' => $this->title($report),
                'error_name' => $report->error_name,
                'error_message' => $report->error_message,
                'updated_at' => now(),
            ]);
    }

    /**
     * Rebuild the counters of the issues whose counters do not match
     * their events.
     *
     * An interrupted backfill leaves the events attached to their
     * issue without the counters rebuilt, and a rerun does not pick
     * those events up again: they are attached. The repair puts the
     * counters back where they belong, with one grouped query and one
     * rebuild per issue that drifted.
     *
     * It answers how many issues it rebuilt.
     */
    public function rebuildDriftedIssues(): int
    {
        $rebuilt = 0;

        foreach ($this->driftedIssueIds() as $issueId) {
            $issue = Issue::find($issueId);

            if ($issue === null) {
                continue;
            }

            $this->rebuild($issue);
            $rebuilt++;
        }

        return $rebuilt;
    }

    /**
     * The issues whose counters do not match their events.
     *
     * The drift is detected with read only queries and the dry run of
     * the backfill asks for this list to tell the operator what it
     * would repair, without repairing anything.
     *
     * The pivot of the affected users is part of the drift: a counter
     * that matches the events while the pivot lost a row is a counter
     * that lies, and a rerun has to notice it. The pivot is compared
     * by identity and not by number of rows, because a pivot that
     * keeps the rows and replaces a user with another one lies too.
     *
     * A project scopes the detection: the queries only read the
     * issues of that project, so the work of a scoped run grows with
     * the project and not with the error history of the instance.
     *
     * @return array<int, mixed>
     */
    public function driftedIssueIds(?Project $project = null): array
    {
        $counterDrift = DB::table('error_reports as events')
            ->join('issues as issues', 'issues.id', '=', 'events.issue_id')
            ->whereNotNull('events.issue_id')
            ->whereNull('issues.deleted_at')
            ->when($project, fn ($query) => $query->where('issues.project_id', $project->id))
            ->groupBy('events.issue_id', 'issues.event_count', 'issues.users_affected')
            ->havingRaw(
                'COUNT(*) <> issues.event_count'
                .' OR COUNT(DISTINCT events.user_id) <> issues.users_affected'
            )
            ->pluck('events.issue_id')
            ->all();

        return array_values(array_unique(array_merge($counterDrift, $this->pivotDriftIssueIds($project))));
    }

    /**
     * The issues whose pivot of affected users does not match the
     * users of their events.
     *
     * The two queries look for the same drift from both sides: a row
     * of the pivot without an event of that user, and an event of a
     * user without a row of the pivot.
     *
     * @return array<int, mixed>
     */
    private function pivotDriftIssueIds(?Project $project = null): array
    {
        $rowsWithoutEvent = DB::table('issue_users')
            ->join('issues', 'issues.id', '=', 'issue_users.issue_id')
            ->whereNull('issues.deleted_at')
            ->when($project, fn ($query) => $query->where('issues.project_id', $project->id))
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('error_reports as pivot_events')
                    ->whereColumn('pivot_events.issue_id', 'issue_users.issue_id')
                    ->whereColumn('pivot_events.user_id', 'issue_users.user_id');
            })
            ->distinct()
            ->pluck('issue_users.issue_id')
            ->all();

        $usersWithoutRow = DB::table('error_reports as affected_events')
            ->join('issues', 'issues.id', '=', 'affected_events.issue_id')
            ->whereNull('issues.deleted_at')
            ->when($project, fn ($query) => $query->where('issues.project_id', $project->id))
            ->whereNotNull('affected_events.user_id')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('issue_users')
                    ->whereColumn('issue_users.issue_id', 'affected_events.issue_id')
                    ->whereColumn('issue_users.user_id', 'affected_events.user_id');
            })
            ->distinct()
            ->pluck('affected_events.issue_id')
            ->all();

        return array_merge($rowsWithoutEvent, $usersWithoutRow);
    }

    /**
     * Recompute the counters of an issue from its events.
     *
     * Everything is aggregated by the database. The events of an issue
     * are the biggest set of rows of the product (that is what an
     * issue is), so they are never loaded into the memory of the
     * process: only the counters, the latest event and the distinct
     * levels come out of the query.
     *
     * The rebuild is one unit of work: the counters and the pivot of
     * the affected users are written inside a transaction, and the row
     * of the issue is locked before the aggregates are read. A
     * concurrent ingest waits for the rebuild instead of incrementing
     * counters that the rebuild is about to overwrite, and a failed
     * rebuild leaves the issue as it was.
     */
    public function rebuild(Issue $issue): void
    {
        DB::transaction(function () use ($issue): void {
            $this->rebuildLocked($issue);
        });
    }

    /**
     * Recompute the counters of an issue inside the transaction of the
     * rebuild.
     */
    private function rebuildLocked(Issue $issue): void
    {
        // The row of the issue is locked before the aggregates are
        // read: an ingest that arrives while the rebuild runs waits
        // for it, and its increment lands on the counters that the
        // rebuild wrote.
        $locked = DB::table('issues')
            ->where('id', $issue->id)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            return;
        }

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

        $level = $this->levelOfEvents(
            (clone $events)->whereNotNull('level')->distinct()->pluck('level')
        );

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
     *
     * The upsert only writes the columns that do not describe the
     * latest event. The metadata of the latest event (the title, the
     * name and the message of the error) has a single writer:
     * {@see refreshLatestEvent()}, which only writes it when the event
     * is newer than the one the issue points at. Writing it here too
     * would let an event that arrives late overwrite the metadata of
     * the newest event, while the issue still points at the newest
     * one.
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
            ['updated_at'],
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
     *
     * It runs inside the transaction of the rebuild: a failed insert
     * leaves the previous pivot and the counters of the issue
     * untouched.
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
     * The level of an issue from the levels of its events.
     *
     * The level of the issue is the most severe level of its events.
     * The level that the issue had before is not a seed: a stale
     * critical would keep the issue critical forever.
     */
    private function levelOfEvents(iterable $levels): string
    {
        $level = null;

        foreach ($levels as $eventLevel) {
            $level = $level === null ? $eventLevel : $this->highestLevel($level, $eventLevel);
        }

        return $level ?? 'error';
    }

    /**
     * Return the most severe of two levels.
     */
    private function highestLevel(?string $current, ?string $candidate): string
    {
        $current = $current ?? 'error';
        $candidate = $candidate ?? 'error';

        $currentWeight = self::LEVEL_WEIGHT[$current] ?? self::LEVEL_WEIGHT['error'];
        $candidateWeight = self::LEVEL_WEIGHT[$candidate] ?? self::LEVEL_WEIGHT['error'];

        return $candidateWeight > $currentWeight ? $candidate : $current;
    }
}
