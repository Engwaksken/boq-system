<?php

namespace App\Livewire\Projects;

use App\Models\Project;
use App\Livewire\Concerns\WithBulkSelection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use \App\Livewire\Concerns\ExportsTables;
    use \App\Livewire\Concerns\UsesPreferredPerPage;
    use WithBulkSelection;
    use WithPagination;

    public string $search = '';

    /** Attention filter, bound to ?filter= so the dashboard queue links to the exact list. */
    #[Url(except: '')]
    public string $filter = '';

    public const FILTERS = ['', 'overdue', 'due-soon', 'draft-no-boq', 'no-date'];

    public int $perPage = 15;
    #[\Livewire\Attributes\Locked] // only changed via sortBy(), which whitelists columns
    public string $sortBy = 'created_at';
    #[\Livewire\Attributes\Locked] // only changed via sortBy(), which whitelists columns
    public string $sortDir = 'desc';
    public array $perPageOptions = [10, 15, 25, 50, 100];

    private const SORTABLE = ['name', 'code', 'client', 'location', 'contract_value', 'status', 'start_date', 'created_at'];

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    /** Same rules as the dashboard's Today queue, so its counts match this list. */
    private function applyFilter($query): void
    {
        $today = now()->toDateString();
        $open = fn ($q) => $q->whereIn('status', ['draft', 'active']);

        match ($this->filter) {
            'overdue' => $open($query)->whereNotNull('expected_completion_date')
                ->whereDate('expected_completion_date', '<', $today),
            'due-soon' => $open($query)->whereNotNull('expected_completion_date')
                ->whereDate('expected_completion_date', '>=', $today)
                ->whereDate('expected_completion_date', '<=', now()->addDays((int) config('boqs.deadline_warning_days', 7))->toDateString()),
            'draft-no-boq' => $query->where('status', 'draft')->whereDoesntHave('boqs'),
            'no-date' => $open($query)->whereNull('expected_completion_date'),
            default => $query,
        };
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function sortBy(string $field): void
    {
        if (! in_array($field, self::SORTABLE, true)) {
            return;
        }

        if ($this->sortBy === $field) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $field;
            $this->sortDir = 'asc';
        }

        $this->resetPage();
    }

    public function bulkDelete(): void
    {
        $user = auth()->user();

        abort_unless($user->hasPermission('projects.edit'), 403);
        $count = Project::query()
            ->whereKey($this->selectedIds())
            ->accessibleTo($user)
            ->get()
            ->each->delete()
            ->count();

        $this->finishBulkAction($count, 'deleted', 'status');
    }

    public function delete(int $id): void
    {
        $user = auth()->user();
        $project = Project::findOrFail($id);

        abort_unless($user->hasPermission('projects.edit') && $project->isAccessibleTo($user), 403);

        $project->delete();

        session()->flash('status', 'Project deleted.');
    }

    public function render()
    {
        $user = auth()->user();
        if (! in_array($this->filter, self::FILTERS, true)) {
            $this->filter = '';
        }
        $canViewBoqs = $user->hasPermission('boq.view');
        $boqScope = fn ($query) => $query->where('organisation_id', $user->organisation_id)
            ->when(! $canViewBoqs, fn ($query) => $query->whereRaw('1 = 0'));

        $projects = Project::query()
            ->accessibleTo($user)
            ->when($this->search !== '', fn ($q) => $q->where(function ($w) {
                $w->where('name', 'like', "%{$this->search}%")
                    ->orWhere('code', 'like', "%{$this->search}%")
                    ->orWhere('client', 'like', "%{$this->search}%")
                    ->orWhere('location', 'like', "%{$this->search}%");
            }))
            ->tap(fn ($query) => $this->applyFilter($query))
            ->withCount(['boqs' => $boqScope])
            ->orderBy($this->sortBy, $this->sortDir)
            ->paginate($this->exportPageSize($this->perPage));

        $projectIds = $projects->getCollection()->pluck('id')->all();
        $visibleBoqIds = $canViewBoqs ? \App\Models\Boq::whereIn('project_id', $projectIds)
            ->where('organisation_id', $user->organisation_id)->pluck('id')->all() : [];
        $totals = app(\App\Services\BoqTotals::class)->forProjects($projectIds, $visibleBoqIds);

        $baseProjectQuery = Project::accessibleTo($user);

        $stats = [
            'total_projects' => (clone $baseProjectQuery)->count(),
            'active_projects' => (clone $baseProjectQuery)->where('status', 'active')->count(),
            'total_boqs' => (clone $baseProjectQuery)->withCount(['boqs' => $boqScope])->get()->sum('boqs_count'),
            'total_value' => (clone $baseProjectQuery)->sum('contract_value'),
        ];

        return view('livewire.projects.index', [
            'projects' => $projects,
            'stats' => $stats,
            'totals' => $totals,
        ]);
    }
}
