<?php

namespace App\Livewire;

use App\Models\Boq;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Services\CommentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Comments on a project or a BOQ. Typing @ followed by a person's name (as
 * shown in the list of people on the project) mentions and notifies them.
 * Only people who can open the project can read, post or be mentioned.
 */
class Comments extends Component
{
    #[Locked]
    public int $projectId;

    #[Locked]
    public ?int $boqId = null;

    public string $body = '';

    public int $limit = 20;

    public function mount(Project $project, ?Boq $boq = null): void
    {
        abort_unless($project->isAccessibleTo(auth()->user()), 403);
        // Livewire may inject an empty model for the optional parameter: treat it as "no BOQ".
        $boq = $boq?->exists ? $boq : null;
        abort_if($boq && $boq->project_id !== $project->id, 404);
        $this->projectId = $project->id;
        $this->boqId = $boq?->id;
    }

    private function project(): Project
    {
        $project = Project::findOrFail($this->projectId);
        abort_unless($project->isAccessibleTo(auth()->user()), 403);

        return $project;
    }

    /** People who can open the project (and so can be mentioned). */
    private function members(Project $project): Collection
    {
        return app(CommentService::class)->members($project);
    }

    public function post(CommentService $service): void
    {
        $project = $this->project();
        $body = $this->validate(['body' => ['required', 'string', 'max:5000']], [], ['body' => __('comment')])['body'];
        $service->post(auth()->user(), $project, $this->boqId ? Boq::find($this->boqId) : null, $body);

        $this->body = '';
    }

    public function delete(int $id): void
    {
        $comment = Comment::where('project_id', $this->project()->id)->findOrFail($id);
        abort_unless(app(CommentService::class)->canDelete(auth()->user(), $comment), 403);
        $comment->delete();
    }

    public function showMore(): void
    {
        $this->limit = min($this->limit + 20, 200);
    }

    public function render()
    {
        $project = $this->project();
        $query = Comment::query()->with(['user:id,name', 'photos:id,comment_id'])
            ->where('project_id', $project->id)
            ->when($this->boqId, fn ($q) => $q->where('boq_id', $this->boqId), fn ($q) => $q->whereNull('boq_id'));

        return view('livewire.comments', [
            'comments' => (clone $query)->latest()->limit($this->limit)->get(),
            'total' => $query->count(),
            'members' => $this->members($project),
        ]);
    }
}
