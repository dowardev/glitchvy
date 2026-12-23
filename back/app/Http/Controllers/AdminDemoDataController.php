<?php

// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Http\Controllers;

use Database\Seeders\DemoIssueDataSeeder;
use Illuminate\Http\Request;

/**
 * Seeds the demo data of the admin that is logged in.
 *
 * The demo data is the same data of the `glitchvy:demo-data` command,
 * but it belongs to the admin that clicks the button of the SPA
 * instead of to a published sandbox account: no account is created and
 * no password is invented.
 */
class AdminDemoDataController extends Controller
{
    /**
     * Seed the demo data of the authenticated admin.
     */
    public function store(Request $request, DemoIssueDataSeeder $seeder)
    {
        if ($this->isRefused()) {
            abort(403, 'The demo data is not available in this environment.');
        }

        $user = $request->user();

        $project = $seeder->projectFor($user);

        $summary = $seeder->seedInto($project);

        return response()->json([
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'issues' => $summary['issues'],
            'events' => $summary['events'],
        ], 201);
    }

    /**
     * Whether the demo data is refused in this environment.
     *
     * The production environment refuses it, the same way the
     * `glitchvy:demo-data` command refuses it. The environment is read
     * from the configuration and from the application, because the two
     * can differ when the environment is changed at runtime.
     *
     * A self-hosted instance that wants to show the demo in production
     * turns it on with the GLITCHVY_DEMO_DATA_ENABLED environment
     * variable.
     */
    private function isRefused(): bool
    {
        if (config('glitchvy.demo_data_enabled')) {
            return false;
        }

        return config('app.env') === 'production' || app()->environment('production');
    }
}
