<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Http\Controllers;

use App\Http\Resources\ErrorReportResource;
use App\Http\Resources\IssueResource;
use App\Models\ErrorReport;
use App\Models\Issue;
use Illuminate\Http\Request;

class AdminIssueController extends Controller
{
    /**
     * The number of events the detail of an issue carries.
     *
     * The detail shows the latest events of the group, not the whole
     * history: an issue that happened ten thousand times must not
     * return ten thousand events in one response.
     */
    private const DETAIL_EVENTS = 20;

    /**
     * Display a listing of issues.
     *
     * The list only holds the issues of the projects the authenticated
     * admin owns (and of the ones nobody owns).
     */
    public function index(Request $request)
    {
        // The list is sorted by the column the admin asks for. The
        // columns are a whitelist, not a free expression: the parameter
        // comes from the query string.
        $sort = match ($request->string('sort')->toString()) {
            'count' => 'event_count',
            'users_affected' => 'users_affected',
            'first_seen_at' => 'first_seen_at',
            'last_seen_at' => 'last_seen_at',
            default => 'last_seen_at',
        };

        $query = Issue::with('project')
            ->visibleTo($request->user())
            ->when($request->filled('status'), function ($q) use ($request) {
                $q->where('status', $request->string('status'));
            })
            ->when($request->filled('level'), function ($q) use ($request) {
                $q->where('level', $request->string('level'));
            })
            ->when($request->filled('project_id'), function ($q) use ($request) {
                $q->where('project_id', $request->integer('project_id'));
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                // The wildcards of the search are escaped: the search
                // looks for the text the admin typed, and a "%" is a
                // character of a title, not "everything".
                $term = self::escapeLike($request->string('search')->toString());

                $q->where(function ($sub) use ($term) {
                    $sub->whereRaw("issues.title LIKE ? ESCAPE '!'", ["%{$term}%"])
                        ->orWhereRaw("issues.error_name LIKE ? ESCAPE '!'", ["%{$term}%"])
                        ->orWhereRaw("issues.error_message LIKE ? ESCAPE '!'", ["%{$term}%"]);
                });
            })
            ->orderByDesc($sort)
            ->orderByDesc('id');

        // `per_page` is the documented parameter; `limit` is accepted as
        // an alias for clients that were written against the earlier one.
        $perPage = $request->integer('per_page', $request->integer('limit', 20));

        $page = $query->cursorPaginate($perPage);

        return response()->json([
            'data' => IssueResource::collection($page->items())->resolve(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'prev_cursor' => $page->previousCursor()?->encode(),
        ]);
    }

    /**
     * Display the specified issue.
     *
     * An issue of a project the authenticated admin does not own is a
     * 404: the caller must not learn that it exists.
     */
    public function show(Request $request, int $id)
    {
        $issue = Issue::with(['project', 'lastErrorReport'])
            ->visibleTo($request->user())
            ->findOrFail($id);

        $events = ErrorReport::where('issue_id', $issue->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_EVENTS)
            ->get();

        return response()->json(array_merge(
            (new IssueResource($issue))->resolve(),
            [
                'events' => ErrorReportResource::collection($events)->resolve(),
                'events_truncated' => $issue->event_count > $events->count(),
            ],
        ));
    }

    /**
     * Update the status of the specified issue.
     *
     * An issue of a project the authenticated admin does not own is a
     * 404: the caller must not learn that it exists.
     */
    public function updateStatus(Request $request, int $id)
    {
        $issue = Issue::with('project')->visibleTo($request->user())->findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|string|in:'.implode(',', Issue::STATUSES),
        ]);

        $issue->update(['status' => $validated['status']]);

        // `fresh()` drops the relations that were loaded, so the project
        // is asked for again: the SPA replaces the issue of its list
        // with this answer and the name of the project has to survive.
        return response()->json(new IssueResource($issue->fresh(['project'])));
    }

    /**
     * Escape the wildcards of a LIKE pattern.
     *
     * The escape character is the exclamation mark: the backslash
     * cannot be used, because MySQL reads it inside a string literal
     * as an escape of the quote.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
