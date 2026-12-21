<?php
// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

use App\Http\Controllers\AdminDemoDataController;
use App\Http\Controllers\AdminErrorController;
use App\Http\Controllers\AdminIssueController;
use App\Http\Controllers\AdminProjectController;
use App\Http\Controllers\AdminScreenshotController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\IngestController;
use App\Http\Controllers\IngestScreenshotController;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use App\Http\Middleware\ThrottleFirstPartyRequests;
use Illuminate\Support\Facades\Route;

// Public SDK ingestion endpoints (project API key required).
// They never open a browser session: the SDK has no cookie to carry.
Route::middleware(['glitchvy.api', 'throttle:glitchvy-ingest'])->prefix('glitchvy')->group(function () {
    Route::post('errors', [IngestController::class, 'store'])->name('glitchvy.errors.store');
    Route::post('errors/{id}/screenshot', [IngestScreenshotController::class, 'store'])
        ->whereNumber('id')
        ->name('glitchvy.screenshot.upload');
});

// Admin SPA endpoints (Sanctum auth required).
Route::middleware([EnsureFrontendRequestsAreStateful::class, 'auth:sanctum'])->prefix('glitchvy')->group(function () {
    Route::get('errors', [AdminErrorController::class, 'index'])->name('glitchvy.errors.index');
    Route::get('errors/{id}', [AdminErrorController::class, 'show'])
        ->whereNumber('id')
        ->name('glitchvy.errors.show');
    Route::patch('errors/{id}/status', [AdminErrorController::class, 'updateStatus'])
        ->whereNumber('id')
        ->name('glitchvy.errors.status');

    Route::get('errors/{id}/screenshot', [AdminScreenshotController::class, 'show'])
        ->whereNumber('id')
        ->name('glitchvy.screenshot.show');

    Route::get('issues', [AdminIssueController::class, 'index'])->name('glitchvy.issues.index');
    Route::get('issues/{id}', [AdminIssueController::class, 'show'])
        ->whereNumber('id')
        ->name('glitchvy.issues.show');
    Route::patch('issues/{id}/status', [AdminIssueController::class, 'updateStatus'])
        ->whereNumber('id')
        ->name('glitchvy.issues.status');
});

Route::middleware([EnsureFrontendRequestsAreStateful::class, 'auth:sanctum'])->group(function () {
    Route::get('projects', [AdminProjectController::class, 'index'])->name('projects.index');
    Route::post('projects', [AdminProjectController::class, 'store'])->name('projects.store');
    Route::get('projects/{id}/api-keys', [AdminProjectController::class, 'apiKeys'])
        ->whereNumber('id')
        ->name('projects.api-keys.index');
    Route::post('projects/{id}/api-keys', [AdminProjectController::class, 'createApiKey'])
        ->whereNumber('id')
        ->name('projects.api-keys.store');

    // The demo data of the admin that is logged in. It is seeded in a
    // project of its own, through the same ingest of the SDK, so the
    // data of the other projects is never touched.
    Route::post('demo-data', [AdminDemoDataController::class, 'store'])->name('demo-data.store');
});

// Public auth endpoints.
// The throttle runs before the session is started.
Route::post('auth/login', [AuthController::class, 'login'])
    ->middleware([ThrottleFirstPartyRequests::class.':login_rate_limit,ip_email', EnsureFrontendRequestsAreStateful::class])
    ->name('auth.login');
Route::post('auth/logout', [AuthController::class, 'logout'])
    ->middleware([EnsureFrontendRequestsAreStateful::class, 'auth:sanctum'])
    ->name('auth.logout');
Route::get('auth/me', [AuthController::class, 'me'])
    ->middleware([EnsureFrontendRequestsAreStateful::class, 'auth:sanctum'])
    ->name('auth.me');

// SPA CSRF cookie endpoint.
// The throttle runs before the session is started: a refused request
// must not create a session record.
Route::get('glitchvy/csrf-cookie', function () {
    return response()->noContent();
})->middleware([ThrottleFirstPartyRequests::class, EnsureFrontendRequestsAreStateful::class])
    ->name('glitchvy.csrf-cookie');
