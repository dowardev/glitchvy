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
     *
     * The projects gain a marker that says whether they are the demo
     * project of their owner.
     *
     * The marker is what makes the demo safe: the demo wipes the data
     * of its project and builds it again, so it may only do that in a
     * project that it owns. The slug cannot carry that meaning, because
     * an admin can create a project with any slug, and a demo that
     * recognized its project by the slug would destroy the data of an
     * ordinary project.
     *
     * The column is false for every project that already exists: a
     * project is only a demo project when the demo created it, or when
     * it proves that it is one.
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
