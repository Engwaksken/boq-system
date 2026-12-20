<?php

namespace App\Livewire\Reports;

use App\Models\FollowUp;
use App\Models\Project;
use App\Services\BoqTotals;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Project summary report: status, dates, owner, BOQ count, review progress,
 * outstanding issues and estimate totals for every project the user can access.
 */
#[Layout('layouts.app')]
class ProjectSummary extends Component
{
    use \App\Livewire\Concerns\ExportsTables;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'from', except: '')]
    public string $dueFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dueTo = '';

    public int $perPage = 25;

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasPermission('reports.view') && auth()->user()->hasPermission('projects.view'), 403);
    }

    public function updated(): void
    {
        if (! in_array($this->status, ['', 'draft', 'active', 'completed', 'archived'], true)) {
            $this->status = '';
        }
        $this->resetPage();
    }

    protected function exportTitle(): string
    {
        return __('Project summary report');
    }

    public function render()
    {
        $user = auth()->user();
        $canBoqs = $user->hasPermission('boq.view');

        $projects = Project::accessibleTo($user)
            ->with('user:id,name')
            ->when($this->search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$this->search}%")->orWhere('code', 'like', "%{$this->search}%")->orWhere('client', 'like', "%{$this->search}%")))
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->when($this->dueFrom !== '' && strtotime($this->dueFrom), fn ($q) => $q->whereDate('expected_completion_date', '>=', $this->dueFrom))
            ->when($this->dueTo !== '' && strtotime($this->dueTo), fn ($q) => $q->whereDate('expected_completion_date', '<=', $this->dueTo))
            ->orderBy('name')
            ->paginate($this->exportPageSize($this->perPage));

        $ids = $projects->getCollection()->pluck('id')->all();
        $boqIds = $canBoqs ? \App\Models\Boq::visibleTo($user)->whereIn('boqs.project_id', $ids)->pluck('boqs.id')->all() : [];
        $totals = app(BoqTotals::class)->forProjects($ids, $boqIds);

        $review = $boqIds === [] ? collect() : DB::table('boq_items')
            ->join('boqs', 'boqs.id', '=', 'boq_items.boq_id')
            ->whereIn('boq_items.boq_id', $boqIds)
            ->groupBy('boqs.project_id')
            ->selectRaw('boqs.project_id, COUNT(*) AS items')
            ->selectRaw("SUM(CASE WHEN boq_items.status = 'approved' THEN 1 ELSE 0 END) AS approved")
            ->selectRaw("SUM(CASE WHEN boq_items.status = 'pending' THEN 1 ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN boq_items.hardware_price_id IS NULL AND (boq_items.status IS NULL OR boq_items.status != 'approved') THEN 1 ELSE 0 END) AS unmatched")
            ->get()->keyBy('project_id');

        $followUps = FollowUp::query()->open()->whereIn('project_id', $ids)
            ->groupBy('project_id')->selectRaw('project_id, COUNT(*) AS open_count')
            ->pluck('open_count', 'project_id');

        $rows = $projects->getCollection()->map(function (Project $project) use ($totals, $review, $followUps) {
            $r = $review->get($project->id);
            $items = (int) ($r->items ?? 0);
            $approved = (int) ($r->approved ?? 0);
            $t = $totals[$project->id] ?? [];

            return [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
                'start_date' => $project->start_date?->toDateString(),
                'due_date' => $project->expected_completion_date?->toDateString(),
                'deadline' => match (true) {
                    $project->expected_completion_date === null => __('No date'),
                    $project->isOverdue() => __('Overdue'),
                    $project->isDueSoon() => __('Due soon'),
                    default => __('On track'),
                },
                'owner' => $project->user?->name,
                'boqs' => (int) ($t['boqs'] ?? 0),
                'items' => $items,
                'review_progress' => $items > 0 ? round($approved / $items * 100).'%' : '—',
                'pending' => (int) ($r->pending ?? 0),
                'unmatched' => (int) ($r->unmatched ?? 0),
                'open_follow_ups' => (int) ($followUps[$project->id] ?? 0),
                'estimated_amount' => round((float) ($t['estimated_amount'] ?? 0), 2),
                'generated_total' => round((float) ($t['generated_total'] ?? 0), 2),
                'currency' => $project->currency,
            ];
        });

        return view('livewire.reports.project-summary', [
            'rows' => $rows,
            'projects' => $projects,
        ]);
    }
}
