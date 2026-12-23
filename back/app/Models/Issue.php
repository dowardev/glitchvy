<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace App\Models;

use Database\Factories\IssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'project_id',
    'fingerprint',
    'title',
    'error_name',
    'error_message',
    'level',
    'status',
    'event_count',
    'users_affected',
    'first_seen_at',
    'last_seen_at',
    'last_error_report_id',
])]
class Issue extends Model
{
    /** @use HasFactory<IssueFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The status of an issue.
     *
     * The issue is the unit the triage works on, so it has its own
     * workflow: an issue can be archived once it is closed for good,
     * which the per-event status does not model.
     */
    public const STATUSES = ['open', 'in_progress', 'resolved', 'ignored', 'archived'];

    /**
     * Check whether a given string is one of the valid issue statuses.
     */
    public static function isValidStatus(string $status): bool
    {
        return in_array($status, self::STATUSES, true);
    }

    protected $casts = [
        'event_count' => 'integer',
        'users_affected' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Scope the query to the issues the given admin is allowed to see.
     *
     * An issue belongs to a project, and a project belongs to an
     * admin: the visibility of the issues is the visibility of their
     * projects, the same rule the error reports follow.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $query->whereHas(
            'project',
            fn (Builder $sub) => $sub->visibleTo($user)
        );
    }

    /**
     * Get the project that owns the issue.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Get the events that belong to the issue.
     */
    public function errorReports(): HasMany
    {
        return $this->hasMany(ErrorReport::class);
    }

    /**
     * Get the latest event of the issue.
     */
    public function lastErrorReport(): BelongsTo
    {
        return $this->belongsTo(ErrorReport::class, 'last_error_report_id');
    }
}
