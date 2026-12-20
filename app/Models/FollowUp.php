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
        'assigned_to', 'created_by', 'due_date', 'status', 'completed_at', 'completed_by', 'client_reference',
    ];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'completed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::created(fn (self $followUp) => \App\Support\Activity::record(
            'follow_up.created', $followUp, \App\Support\Activity::projectRef($followUp->project_id), null,
            ['title' => $followUp->title, 'assigned_to' => $followUp->assigned_to, 'due_date' => $followUp->due_date?->toDateString()],
            $followUp->organisation_id,
        ));

        static::updated(function (self $followUp): void {
            foreach (['status' => $followUp->status === self::DONE ? 'follow_up.completed' : 'follow_up.reopened', 'assigned_to' => 'follow_up.reassigned', 'due_date' => 'follow_up.rescheduled'] as $field => $action) {
                if ($followUp->wasChanged($field)) {
                    \App\Support\Activity::record($action, $followUp, \App\Support\Activity::projectRef($followUp->project_id),
                        [$field => $followUp->getOriginal($field) instanceof \DateTimeInterface ? $followUp->getOriginal($field)->format('Y-m-d') : $followUp->getOriginal($field)],
                        [$field => $followUp->{$field} instanceof \DateTimeInterface ? $followUp->{$field}->format('Y-m-d') : $followUp->{$field}, 'title' => $followUp->title],
                        $followUp->organisation_id);
                }
            }
        });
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
