<?php

namespace App\Livewire\Projects;

use App\Livewire\Boqs\Activity as BoqActivity;
use App\Models\AuditLog;
use App\Models\Project;
use App\Support\Activity as ActivityLog;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Who changed what and when on a project: follow-ups, comments and its BOQs' decisions. */
class Activity extends Component
{
    #[Locked]
    public int $projectId;

    public int $limit = 30;

    public function mount(Project $project): void
    {
        abort_unless($project->isAccessibleTo(auth()->user()), 403);
        $this->projectId = $project->id;
    }

    public function placeholder(): string
    {
        return '<div class="boq-card p-6 text-sm text-slate-500">'.e(__('Loading activity…')).'</div>';
    }

    public function showMore(): void
    {
        $this->limit = min($this->limit + 30, 300);
    }

    public function render()
    {
        $project = Project::findOrFail($this->projectId);
        abort_unless($project->isAccessibleTo(auth()->user()), 403);

        $references = [ActivityLog::projectRef($project->id)];
        if (auth()->user()->hasPermission('boq.view')) {
            foreach ($project->boqs()->pluck('id') as $boqId) {
                $references[] = ActivityLog::boqRef($boqId);
            }
        }

        $logs = AuditLog::query()->with('user:id,name')
            ->whereIn('reference', $references)
            ->latest()->limit($this->limit + 1)->get();

        return view('livewire.boqs.activity', [
            'entries' => $logs->take($this->limit)->map(fn (AuditLog $log) => [
                'at' => $log->created_at,
                'user' => $log->user?->name,
                'action' => BoqActivity::label($log->action),
                'detail' => BoqActivity::detail($log),
            ]),
            'hasMore' => $logs->count() > $this->limit,
        ]);
    }
}
