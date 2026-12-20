<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Comments on a project or BOQ (site notes from the phone are project comments).
 * "@" followed by a project member's full name mentions and notifies them.
 */
class CommentService
{
    public function __construct(private NotificationDispatcher $dispatcher) {}

    /** People who can open the project (and so can be mentioned). */
    public function members(Project $project): Collection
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

    public function post(User $user, Project $project, ?Boq $boq, string $body, ?string $clientReference = null): Comment
    {
        abort_unless($project->isAccessibleTo($user), 403);
        abort_if($boq && $boq->project_id !== $project->id, 404);
        $data = Validator::make(['body' => $body, 'client_reference' => $clientReference], [
            'body' => ['required', 'string', 'max:5000'],
            'client_reference' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [], ['body' => __('comment')])->validate();
        $body = trim($data['body']);

        // Sent again by the phone after a lost response: return the saved one.
        if (filled($clientReference)) {
            $existing = Comment::where('user_id', $user->id)->where('client_reference', $clientReference)->first();
            if ($existing) {
                return $existing;
            }
        }

        // A mention is "@" followed by a member's full name (longest names first).
        $mentioned = $this->members($project)
            ->sortByDesc(fn (User $member) => mb_strlen($member->name))
            ->filter(fn (User $member) => $member->id !== $user->id && mb_stripos($body, '@'.$member->name) !== false)
            ->values();

        $comment = Comment::create([
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'boq_id' => $boq?->id,
            'user_id' => $user->id,
            'body' => $body,
            'mentions' => $mentioned->pluck('id')->all() ?: null,
            'client_reference' => $clientReference ?: null,
        ]);

        Activity::record('comment.posted', $comment, $boq ? Activity::boqRef($boq->id) : Activity::projectRef($project->id),
            null, ['body' => Str::limit($body, 200)], $project->organisation_id);

        $url = $boq ? route('boqs.show', $boq) : route('projects.show', $project).'#comments';
        foreach ($mentioned as $member) {
            $this->dispatcher->notify(
                user: $member,
                category: 'project_updates',
                type: 'project',
                title: __(':name mentioned you', ['name' => $user->name]),
                message: __('On ":where": :excerpt', ['where' => $boq?->name ?? $project->name, 'excerpt' => Str::limit($body, 140)]),
                data: ['project_id' => $project->id, 'boq_id' => $boq?->id, 'comment_id' => $comment->id],
                url: $url,
                dedupeKey: "comment-mention-{$comment->id}-{$member->id}",
            );
        }

        return $comment;
    }

    public function canDelete(User $user, Comment $comment): bool
    {
        return $comment->user_id === $user->id || $user->hasPermission('projects.edit');
    }
}
