<?php

namespace App\Livewire\Reports;

use App\Models\Boq;
use App\Models\FollowUp;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Action and deadline report: open follow-ups, project deadlines and BOQ items
 * waiting for review, with owner, due date, status and age in days.
 */
#[Layout('layouts.app')]
class Actions extends Component
{
    use \App\Livewire\Concerns\ExportsTables;

    /** '' (all) | follow-up | deadline | review */
    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $project = '';

    #[Url(except: false)]
    public bool $overdueOnly = false;

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasPermission('reports.view') && auth()->user()->hasPermission('projects.view'), 403);
    }

    public function updated(): void
    {
        if (! in_array($this->type, ['', 'follow-up', 'deadline', 'review'], true)) {
            $this->type = '';
        }
    }

    protected function exportTitle(): string
    {
        return __('Actions and deadlines report');
    }

    /** @return Collection<int, array> */
    private function rows(): Collection
    {
        $user = auth()->user();
        $today = today();
        $projectIds = Project::accessibleTo($user)
            ->when($this->project !== '', fn ($q) => $q->whereKey((int) $this->project))
            ->pluck('id');
        $rows = collect();

        if (in_array($this->type, ['', 'follow-up'], true)) {
            FollowUp::query()->open()->whereIn('project_id', $projectIds)
                ->with(['project:id,name', 'assignee:id,name'])
                ->get()
                ->each(function (FollowUp $f) use ($rows, $today) {
                    $rows->push([
                        'type' => __('Follow-up'),
                        'issue' => $f->title,
                        'project' => $f->project?->name,
                        'owner' => $f->assignee?->name ?? __('Unassigned'),
                        'due_date' => $f->due_date?->toDateString(),
                        'status' => $f->isOverdue() ? __('Overdue') : __('Open'),
                        'age_days' => (int) $f->created_at->startOfDay()->diffInDays($today),
                        'overdue' => $f->isOverdue(),
                        'url' => route('projects.show', $f->project_id).'#follow-ups',
                    ]);
                });
        }

        if (in_array($this->type, ['', 'deadline'], true)) {
            $window = (int) config('boqs.deadline_warning_days', 7);
            Project::query()->whereIn('id', $projectIds)->whereIn('status', ['draft', 'active'])
                ->whereNotNull('expected_completion_date')
                ->whereDate('expected_completion_date', '<=', $today->copy()->addDays($window)->toDateString())
                ->with('user:id,name')
                ->get()
                ->each(function (Project $p) use ($rows, $today) {
                    $overdue = $p->isOverdue();
                    $rows->push([
                        'type' => __('Project deadline'),
                        'issue' => $overdue ? __('Expected completion date has passed') : __('Completion date approaching'),
                        'project' => $p->name,
                        'owner' => $p->user?->name,
                        'due_date' => $p->expected_completion_date->toDateString(),
                        'status' => $overdue ? __('Overdue') : __('Due soon'),
                        'age_days' => $overdue ? (int) $p->expected_completion_date->startOfDay()->diffInDays($today) : 0,
                        'overdue' => $overdue,
                        'url' => route('projects.show', $p),
                    ]);
                });
        }

        if (in_array($this->type, ['', 'review'], true) && $user->hasPermission('boq.view')) {
            $pending = DB::table('boq_items')
                ->whereIn('boq_id', Boq::visibleTo($user)->whereIn('project_id', $projectIds)->select('boqs.id'))
                ->where('status', 'pending')
                ->groupBy('boq_id')
                ->selectRaw('boq_id, COUNT(*) AS items, MIN(created_at) AS oldest')
                ->get();
            $boqs = Boq::with(['project:id,name', 'owner:id,name'])->whereIn('id', $pending->pluck('boq_id'))->get()->keyBy('id');

            foreach ($pending as $group) {
                $boq = $boqs->get($group->boq_id);
                if (! $boq) {
                    continue;
                }
                $rows->push([
                    'type' => __('BOQ review'),
                    'issue' => trans_choice(':count item awaiting review in :boq|:count items awaiting review in :boq', (int) $group->items, ['count' => (int) $group->items, 'boq' => $boq->name]),
                    'project' => $boq->project?->name,
                    'owner' => $boq->owner?->name,
                    'due_date' => null,
                    'status' => __('Pending'),
                    'age_days' => $group->oldest ? (int) \Illuminate\Support\Carbon::parse($group->oldest)->startOfDay()->diffInDays($today) : 0,
                    'overdue' => false,
                    'url' => route('boqs.show', ['boq' => $boq, 'status' => 'pending']),
                ]);
            }
        }

        return $rows
            ->when($this->overdueOnly, fn ($c) => $c->where('overdue', true))
            ->sortBy([['overdue', 'desc'], ['due_date', 'asc'], ['age_days', 'desc']])
            ->values();
    }

    public function render()
    {
        return view('livewire.reports.actions', [
            'rows' => $this->rows(),
            'projectOptions' => Project::accessibleTo(auth()->user())->orderBy('name')->pluck('name', 'id'),
        ]);
    }
}
