<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();

            // The grouping key of the issue: a hash of the error type
            // and the normalized top frames of the stack trace. It is
            // unique per project, so two projects can group the same
            // error independently.
            $table->string('fingerprint', 64);

            // Human-readable summary of the issue. It is refreshed with
            // the latest event, so it always describes the current
            // shape of the failure.
            $table->string('title');
            $table->string('error_name')->nullable();
            $table->text('error_message')->nullable();
            $table->enum('level', ['debug', 'info', 'warning', 'error', 'critical'])->default('error');

            // The status of the issue is the one the triage uses. The
            // per-event status stays on the event itself.
            $table->enum('status', ['open', 'in_progress', 'resolved', 'ignored', 'archived'])->default('open');

            // The counters of the issue.
            $table->unsignedBigInteger('event_count')->default(1);
            $table->unsignedBigInteger('users_affected')->default(0);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');

            // The latest event of the issue, so the list and the detail
            // can show it without a second query.
            $table->foreignId('last_error_report_id')->nullable()->constrained('error_reports')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['project_id', 'fingerprint']);
            $table->index(['project_id', 'status', 'last_seen_at']);
            $table->index(['project_id', 'level', 'last_seen_at']);
        });

        // The distinct users affected by an issue. The column is the
        // application-level user id carried by the event (the same one
        // `error_reports.user_id` holds), not the id of an admin.
        Schema::create('issue_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');

            $table->unique(['issue_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issue_users');
        Schema::dropIfExists('issues');
    }
};
