<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Http\Resources;

use App\Models\Issue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shapes an {@see Issue} for the admin SPA.
 *
 * An issue is a group of error reports, so its shape is the shape of
 * an error report with the fields of the group: how many events it
 * holds, how many users it affected and when it was seen for the
 * first and the last time.
 */
class IssueResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Issue $r */
        $r = $this->resource;

        return [
            'id' => $r->id,
            'project_id' => $r->project_id,
            'project' => $r->relationLoaded('project') && $r->project
                ? ['id' => $r->project->id, 'name' => $r->project->name]
                : null,
            'fingerprint' => $r->fingerprint,
            'title' => $r->title,
            'level' => $r->level,
            'status' => $r->status,
            'count' => $r->event_count,
            'users_affected' => $r->users_affected,
            'message' => $r->error_message,
            'type' => $r->error_name,
            'first_seen_at' => optional($r->first_seen_at)?->toIso8601String(),
            'last_seen_at' => optional($r->last_seen_at)?->toIso8601String(),
            'last_error_report_id' => $r->last_error_report_id,
            'created_at' => optional($r->created_at)?->toIso8601String(),
            'updated_at' => optional($r->updated_at)?->toIso8601String(),
        ];
    }
}
