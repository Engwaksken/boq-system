<?php

namespace App\Services;

use App\Models\FollowUp;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Follow-ups on a project, shared by the project page and the mobile API.
 * Anyone who can edit projects adds them; the assignee, the creator or a
 * project editor marks them done.
 */
class FollowUpService
{
    public function __construct(private NotificationDispatcher $dispatcher) {}

    public function canAdd(User $user): bool
    {
        return $user->hasPermission('projects.edit');
    }

    /** People who can open the project, and so can be given its follow-ups. */
    public function assignable(Project $project): Collection
    {
        return User::query()
            ->when($project->organisation_id === null,
                fn ($q) => $q->whereKey($project->user_id),
                fn ($q) => $q->where('organisation_id', $project->organisation_id))
            ->orderBy('name')
            ->get(['id', 'name', 'organisation_id'])
            ->filter(fn (User $user) => $project->isAccessibleTo($user))
            ->values();
    }

    /**
     * @param  array{title: string, notes?: ?string, assigned_to: int|string, due_date?: ?string, boq_id?: int|string|null, client_reference?: ?string}  $data
     */
    public function create(User $user, Project $project, array $data): FollowUp
    {
        abort_unless($project->isAccessibleTo($user) && $this->canAdd($user), 403);
        $data = $this->validate($project, $data);

        // Sent again by the phone after a lost response: return the saved one.
        if (filled($data['client_reference'] ?? null)) {
            $existing = FollowUp::where('created_by', $user->id)->where('client_reference', $data['client_reference'])->first();
            if ($existing) {
                return $existing;
            }
        }

        $followUp = FollowUp::create([
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'boq_id' => ($data['boq_id'] ?? null) ?: null,
            'title' => trim($data['title']),
            'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
            'assigned_to' => (int) $data['assigned_to'],
            'created_by' => $user->id,
            'due_date' => ($data['due_date'] ?? null) ?: null,
            'status' => FollowUp::OPEN,
            'client_reference' => ($data['client_reference'] ?? null) ?: null,
        ]);

        if ($followUp->assigned_to !== $user->id) {
            $this->notifyAssignee($user, $followUp, $project, "follow-up-assigned-{$followUp->id}");
        }

        return $followUp;
    }

    /** Validation shared with editing on the project page. */
    public function validate(Project $project, array $data): array
    {
        $assignable = $this->assignable($project)->pluck('id')->map(fn ($id) => (string) $id)->all();

        return Validator::make($data, [
            'title' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['required', Rule::in($assignable)],
            'due_date' => ['nullable', 'date'],
            'boq_id' => ['nullable', Rule::exists('boqs', 'id')->where('project_id', $project->id)],
            'client_reference' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [], [
            'title' => __('task'), 'assigned_to' => __('owner'), 'due_date' => __('due date'), 'boq_id' => __('BOQ'),
        ])->validate();
    }

    /** Mark done or reopen. Setting the status it already has changes nothing. */
    public function setDone(User $user, FollowUp $followUp, bool $done): FollowUp
    {
        abort_unless($followUp->project && $followUp->project->isAccessibleTo($user) && $followUp->canBeUpdatedBy($user), 403);

        if (($followUp->status === FollowUp::DONE) !== $done) {
            $followUp->update([
                'status' => $done ? FollowUp::DONE : FollowUp::OPEN,
                'completed_at' => $done ? now() : null,
                'completed_by' => $done ? $user->id : null,
            ]);
        }

        return $followUp;
    }

    public function notifyAssignee(User $actor, FollowUp $followUp, Project $project, string $dedupeKey): void
    {
        $followUp->loadMissing('assignee');
        if (! $followUp->assignee) {
            return;
        }

        $this->dispatcher->notify(
            user: $followUp->assignee,
            category: 'deadlines',
            type: 'project',
            title: __('New follow-up: :title', ['title' => $followUp->title]),
            message: __(':name assigned you a follow-up on ":project".', ['name' => $actor->name, 'project' => $project->name])
                .($followUp->due_date ? ' '.__('Due :date.', ['date' => $followUp->due_date->toDateString()]) : ''),
            data: ['project_id' => $project->id, 'follow_up_id' => $followUp->id],
            url: route('projects.show', $project).'#follow-ups',
            dedupeKey: $dedupeKey,
        );
    }
}
