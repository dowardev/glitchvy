<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Support;

use App\Models\ErrorReport;
use App\Models\Issue;

/**
 * What the ingest did with one event.
 *
 * The three states are the three answers of the ingest: the event was
 * stored, the event was already there (a retry of the SDK) or the
 * event id belongs to another project (a conflict the client has to
 * resolve).
 */
final class IngestResult
{
    /** The event was stored and grouped into its issue. */
    public const CREATED = 'created';

    /** The event was already stored: the client can stop retrying. */
    public const DEDUPLICATED = 'deduplicated';

    /** The event id is already in use by another project. */
    public const CONFLICT = 'conflict';

    private function __construct(
        public readonly string $status,
        public readonly ?ErrorReport $report,
        public readonly ?Issue $issue,
        public readonly string $eventId,
    ) {
    }

    /**
     * The event was stored.
     */
    public static function created(ErrorReport $report, ?Issue $issue): self
    {
        return new self(self::CREATED, $report, $issue, (string) $report->event_id);
    }

    /**
     * The event was already there.
     */
    public static function deduplicated(ErrorReport $report): self
    {
        return new self(self::DEDUPLICATED, $report, null, (string) $report->event_id);
    }

    /**
     * The event id belongs to another project.
     */
    public static function conflict(string $eventId): self
    {
        return new self(self::CONFLICT, null, null, $eventId);
    }
}
