<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Http\Controllers;

use App\Rules\StringMap;
use App\Support\IngestResult;
use App\Support\IngestService;
use Illuminate\Http\Request;

class IngestController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * The ingest service stores the event and groups it into its issue,
     * so the triage works on issues and not on a stream of events.
     */
    public function __construct(private readonly IngestService $ingest)
    {
    }
    /**
     * Store a new error report.
     */
    public function store(Request $request)
    {
        $project = $request->attributes->get('project');

        $validated = $request->validate([
            'event_id' => 'nullable|uuid',
            'app_version' => 'nullable|string|max:50',
            'environment' => 'required|string|max:50',
            'platform' => 'nullable|string|max:50',
            'route' => 'nullable|string|max:255',
            'user_agent' => 'nullable|string',
            'level' => 'nullable|in:debug,info,warning,error,critical',
            'error_name' => 'required|string|max:255',
            'error_message' => 'required|string',
            'error_type' => 'nullable|string|max:255',
            'error_stack' => 'nullable|string',
            'entity_type' => 'nullable|string|max:100',
            'entity_id' => 'nullable|integer',
            'operation' => 'nullable|string|max:100',
            'tags' => ['nullable', 'array', new StringMap],
            'data' => 'nullable|array',
            'user_id' => 'nullable|integer',
            'user_payload' => 'nullable|array',
            'breadcrumbs' => 'nullable|array',
        ]);

        // The service mints the missing event id, scrubs the free-form
        // columns, deduplicates the retries and writes the event with
        // its issue in one transaction.
        $result = $this->ingest->ingest($project, $validated);

        if ($result->status === IngestResult::CONFLICT) {
            // The event id belongs to another project: the client has
            // to resolve it, it is not a retry.
            return response()->json([
                'message' => 'The event_id is already in use by another project.',
            ], 409);
        }

        if ($result->status === IngestResult::DEDUPLICATED) {
            return response()->json([
                'id' => $result->report->id,
                'event_id' => $result->report->event_id,
                'deduplicated' => true,
            ], 200);
        }

        return response()->json([
            'id' => $result->report->id,
            'event_id' => $result->report->event_id,
        ], 201);
    }
};