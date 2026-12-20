<?php

namespace App\Livewire;

use App\Models\Boq;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationDispatcher;
use App\Support\Activity;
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
        return User::query()
            ->when($project->organisation_id === null,
                fn ($q) => $q->whereKey($project->user_id),
                fn ($q) => $q->where('organisation_id', $project->organisation_id))
            ->orderBy('name')
            ->get(['id', 'name', 'organisation_id'])
            ->filter(fn (User $user) => $project->isAccessibleTo($user))
            ->values();
    }

    public function post(NotificationDispatcher $dispatcher): void
    {
        $project = $this->project();
        $body = trim($this->validate(['body' => ['required', 'string', 'max:5000']], [], ['body' => __('comment')])['body']);
        $user = auth()->user();

        // A mention is "@" followed by a member's full name (longest names first).
        $mentioned = $this->members($project)
            ->sortByDesc(fn (User $member) => mb_strlen($member->name))
            ->filter(fn (User $member) => $member->id !== $user->id && mb_stripos($body, '@'.$member->name) !== false)
            ->values();

        $comment = Comment::create([
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'boq_id' => $this->boqId,
            'user_id' => $user->id,
            'body' => $body,
            'mentions' => $mentioned->pluck('id')->all() ?: null,
        ]);

        Activity::record('comment.posted', $comment, $this->boqId ? Activity::boqRef($this->boqId) : Activity::projectRef($project->id),
            null, ['body' => Str::limit($body, 200)], $project->organisation_id);

        $boq = $this->boqId ? Boq::find($this->boqId) : null;
        $url = $boq ? route('boqs.show', $boq) : route('projects.show', $project).'#comments';
        foreach ($mentioned as $member) {
            $dispatcher->notify(
                user: $member,
                category: 'project_updates',
                type: 'project',
                title: __(':name mentioned you', ['name' => $user->name]),
                message: __('On ":where": :excerpt', ['where' => $boq?->name ?? $project->name, 'excerpt' => Str::limit($body, 140)]),
                data: ['project_id' => $project->id, 'boq_id' => $this->boqId, 'comment_id' => $comment->id],
                url: $url,
                dedupeKey: "comment-mention-{$comment->id}-{$member->id}",
            );
        }

        $this->body = '';
    }

    public function delete(int $id): void
    {
        $comment = Comment::where('project_id', $this->project()->id)->findOrFail($id);
        abort_unless($comment->user_id === auth()->id() || auth()->user()->hasPermission('projects.edit'), 403);
        $comment->delete();
    }

    public function showMore(): void
    {
        $this->limit = min($this->limit + 20, 200);
    }

    public function render()
    {
        $project = $this->project();
        $query = Comment::query()->with('user:id,name')
            ->where('project_id', $project->id)
            ->when($this->boqId, fn ($q) => $q->where('boq_id', $this->boqId), fn ($q) => $q->whereNull('boq_id'));

        return view('livewire.comments', [
            'comments' => (clone $query)->latest()->limit($this->limit)->get(),
            'total' => $query->count(),
            'members' => $this->members($project),
        ]);
    }
}
