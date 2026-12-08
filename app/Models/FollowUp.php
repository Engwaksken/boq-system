<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A follow-up task on a project: owner, due date and open/done status. */
class FollowUp extends Model
{
    public const OPEN = 'open';

    public const DONE = 'done';

    protected $fillable = [
        'organisation_id', 'project_id', 'boq_id', 'title', 'notes',
        'assigned_to', 'created_by', 'due_date', 'status', 'completed_at', 'completed_by',
    ];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'completed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function boq(): BelongsTo
    {
        return $this->belongsTo(Boq::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    public function isOverdue(): bool
    {
        return $this->status === self::OPEN && $this->due_date !== null && $this->due_date->isBefore(today());
    }

    /**
     * Who may mark it done or reopen it: the assignee, the creator, or anyone who
     * can edit the project. Project access is checked separately by the caller.
     */
    public function canBeUpdatedBy(User $user): bool
    {
        return $user->id === $this->assigned_to
            || $user->id === $this->created_by
            || $user->hasPermission('projects.edit');
    }
}
