<?php

namespace App\Livewire\Projects;

use App\Models\FollowUp;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Follow-up tasks on a project page: anyone who can edit the project adds and
 * assigns them; the assignee, the creator or a project editor marks them done.
 * Only people who can access the project can be assigned.
 */
class FollowUps extends Component
{
    #[Locked]
    public int $projectId;

    public bool $showForm = false;

    /** Follow-up being edited (reassigned / rescheduled); null when adding. */
    #[Locked]
    public ?int $editingId = null;

    public bool $showDone = false;

    public array $form = ['title' => '', 'notes' => '', 'assigned_to' => '', 'due_date' => '', 'boq_id' => ''];

    public function mount(Project $project): void
    {
        abort_unless($project->isAccessibleTo(auth()->user()), 403);
        $this->projectId = $project->id;
    }

    private function project(): Project
    {
        $project = Project::findOrFail($this->projectId);
        abort_unless($project->isAccessibleTo(auth()->user()), 403);

        return $project;
    }

    private function canManage(): bool
    {
        return auth()->user()->hasPermission('projects.edit');
    }

    /** People who can open this project, and so can be given its follow-ups. */
    private function assignableUsers(Project $project): Collection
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

    public function openForm(): void
    {
        abort_unless($this->canManage(), 403);
        $this->editingId = null;
        $this->form = ['title' => '', 'notes' => '', 'assigned_to' => (string) auth()->id(), 'due_date' => '', 'boq_id' => ''];
        $this->resetValidation();
        $this->showForm = true;
    }

    /** Edit an open follow-up: hand it over to someone else or change its due date. */
    public function editFollowUp(int $id): void
    {
        $followUp = $this->project()->followUps()->findOrFail($id);
        abort_unless($this->canManage() || auth()->id() === $followUp->created_by, 403);

        $this->editingId = $followUp->id;
        $this->form = [
            'title' => $followUp->title,
            'notes' => (string) $followUp->notes,
            'assigned_to' => (string) $followUp->assigned_to,
            'due_date' => $followUp->due_date?->toDateString() ?? '',
            'boq_id' => (string) ($followUp->boq_id ?? ''),
        ];
        $this->resetValidation();
        $this->showForm = true;
    }

    public function save(NotificationDispatcher $dispatcher): void
    {
        $project = $this->project();
        $existing = $this->editingId ? $project->followUps()->findOrFail($this->editingId) : null;
        abort_unless($this->canManage() || ($existing && auth()->id() === $existing->created_by), 403);
        $assignable = $this->assignableUsers($project)->pluck('id')->all();

        $data = $this->validate([
            'form.title' => ['required', 'string', 'max:255'],
            'form.notes' => ['nullable', 'string', 'max:2000'],
            'form.assigned_to' => ['required', Rule::in(array_map('strval', $assignable))],
            'form.due_date' => ['nullable', 'date'],
            'form.boq_id' => ['nullable', Rule::exists('boqs', 'id')->where('project_id', $project->id)],
        ], [], [
            'form.title' => __('task'), 'form.assigned_to' => __('owner'), 'form.due_date' => __('due date'), 'form.boq_id' => __('BOQ'),
        ])['form'];

        $user = auth()->user();

        if ($existing) {
            $previousAssignee = $existing->assigned_to;
            $existing->update([
                'boq_id' => $data['boq_id'] ?: null,
                'title' => trim($data['title']),
                'notes' => filled($data['notes']) ? trim($data['notes']) : null,
                'assigned_to' => (int) $data['assigned_to'],
                'due_date' => $data['due_date'] ?: null,
            ]);

            if ($existing->assigned_to !== $previousAssignee && $existing->assigned_to !== $user->id) {
                $this->notifyAssignee($dispatcher, $existing, $project, "follow-up-reassigned-{$existing->id}-{$existing->assigned_to}");
            }

            $this->showForm = false;
            $this->editingId = null;

            return;
        }

        $followUp = FollowUp::create([
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'boq_id' => $data['boq_id'] ?: null,
            'title' => trim($data['title']),
            'notes' => filled($data['notes']) ? trim($data['notes']) : null,
            'assigned_to' => (int) $data['assigned_to'],
            'created_by' => $user->id,
            'due_date' => $data['due_date'] ?: null,
            'status' => FollowUp::OPEN,
        ]);

        if ($followUp->assigned_to !== $user->id) {
            $this->notifyAssignee($dispatcher, $followUp, $project, "follow-up-assigned-{$followUp->id}");
        }

        $this->showForm = false;
    }

    private function notifyAssignee(NotificationDispatcher $dispatcher, FollowUp $followUp, Project $project, string $dedupeKey): void
    {
        $followUp->loadMissing('assignee');
        if (! $followUp->assignee) {
            return;
        }

        $dispatcher->notify(
            user: $followUp->assignee,
            category: 'deadlines',
            type: 'project',
            title: __('New follow-up: :title', ['title' => $followUp->title]),
            message: __(':name assigned you a follow-up on ":project".', ['name' => auth()->user()->name, 'project' => $project->name])
                .($followUp->due_date ? ' '.__('Due :date.', ['date' => $followUp->due_date->toDateString()]) : ''),
            data: ['project_id' => $project->id, 'follow_up_id' => $followUp->id],
            url: route('projects.show', $project).'#follow-ups',
            dedupeKey: $dedupeKey,
        );
    }

    public function toggleDone(int $id): void
    {
        $followUp = $this->project()->followUps()->findOrFail($id);
        $user = auth()->user();
        abort_unless($followUp->canBeUpdatedBy($user), 403);

        $done = $followUp->status === FollowUp::OPEN;
        $followUp->update([
            'status' => $done ? FollowUp::DONE : FollowUp::OPEN,
            'completed_at' => $done ? now() : null,
            'completed_by' => $done ? $user->id : null,
        ]);
    }

    public function delete(int $id): void
    {
        $followUp = $this->project()->followUps()->findOrFail($id);
        $user = auth()->user();
        abort_unless($user->id === $followUp->created_by || $this->canManage(), 403);

        $followUp->delete();
    }

    public function render()
    {
        $project = $this->project();
        $user = auth()->user();
        $all = $project->followUps()->with(['assignee:id,name', 'creator:id,name', 'completer:id,name', 'boq:id,name'])
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')->get();

        return view('livewire.projects.follow-ups', [
            'open' => $all->where('status', FollowUp::OPEN)->values(),
            'done' => $all->where('status', FollowUp::DONE)->sortByDesc('completed_at')->values(),
            'canManage' => $this->canManage(),
            'assignable' => $this->showForm ? $this->assignableUsers($project) : collect(),
            'boqs' => $this->showForm && $user->hasPermission('boq.view') ? $project->boqs()->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }
}
