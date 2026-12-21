<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Support;

use App\Models\ErrorReport;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The core of the ingest.
 *
 * The HTTP endpoint of the SDK and the demo data of the admin SPA go
 * through this service, so the events of the demo are stored, deduped
 * and grouped exactly like the events of an SDK: the demo is not a
 * second way of writing the tables, it is the same way.
 */
class IngestService
{
    public function __construct(private readonly IssueResolver $issues)
    {
    }

    /**
     * Store one event of a project and group it into its issue.
     *
     * @param  array<string, mixed>  $payload  The already validated payload of the event.
     */
    public function ingest(Project $project, array $payload): IngestResult
    {
        // The SDK assigns a UUID per captured event and the same event
        // may be retried (network blip, queued offline flush, etc.). If
        // the same event_id comes in twice for the same project, the
        // existing row is returned so the client stops retrying. The
        // error_reports table doesn't track a "count" or a "last_seen_at"
        // — each event_id is its own row.
        //
        // When the payload carries no event_id we mint one server-side.
        // The column is UNIQUE, but a unique index does not constrain
        // NULLs, so a NULL event_id would let every concurrent ingest
        // insert its own row with the index silently doing nothing.
        // Minting the id here keeps the index meaningful and guarantees
        // every stored report is addressable by a unique event id.
        //
        // Note: two payloads that both omit event_id are genuinely two
        // different events as far as the server is concerned — there is
        // no shared identity to deduplicate on. The SDK always sends an
        // event_id, so the retry path is the one that matters.
        if (empty($payload['event_id'])) {
            $payload['event_id'] = (string) Str::uuid();
        }

        // Second PII layer: the free-form columns are stored scrubbed, so a
        // client that does not use the SDK (or an SDK that missed a field)
        // cannot store credentials verbatim. The SDK's own scrubber stays
        // the first layer; this one mirrors its rules.
        foreach (['data', 'user_payload', 'breadcrumbs'] as $column) {
            if (array_key_exists($column, $payload) && $payload[$column] !== null) {
                $payload[$column] = PayloadScrubber::scrub($payload[$column]);
            }
        }

        $existing = ErrorReport::where('project_id', $project->id)
            ->where('event_id', $payload['event_id'])
            ->first();

        if ($existing) {
            return IngestResult::deduplicated($existing);
        }

        try {
            [$report, $issue] = DB::transaction(function () use ($project, $payload): array {
                // The event and the issue it belongs to are written in the
                // same transaction: an event without its issue (or an issue
                // without its event) would be a broken group.
                $report = ErrorReport::create([
                    'project_id' => $project->id,
                    ...$payload,
                ]);

                $issue = $this->issues->resolve($project, $report);

                return [$report, $issue];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The unique index of the event id covers the whole table,
            // not one project, so the row that collides can belong to
            // another project. The answer depends on which one it is:
            // the same project is a retry, another project is a
            // conflict the client has to resolve.
            $winner = ErrorReport::where('event_id', $payload['event_id'])->first();

            if ($winner === null) {
                throw $exception;
            }

            if ((int) $winner->project_id !== (int) $project->id) {
                return IngestResult::conflict((string) $payload['event_id']);
            }

            // Two SDK instances both sent the same event_id in parallel
            // and both lost the existing-row check above. Re-read the
            // winning row and report it as deduplicated so the client
            // stops retrying.
            return IngestResult::deduplicated($winner);
        }

        return IngestResult::created($report, $issue);
    }
}
