<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\CommentPhoto;
use App\Models\FollowUp;
use App\Models\Project;
use App\Services\CommentPhotoService;
use App\Services\CommentService;
use App\Services\FollowUpService;
use Illuminate\Http\Request;

/**
 * Follow-ups and site notes for the mobile app. Site notes are project
 * comments, optionally with photos. Creating either accepts a
 * client_reference so the phone can safely send one again after going offline.
 */
class FieldController extends Controller
{
    private function project(Request $request, Project $project): Project
    {
        abort_unless($project->isAccessibleTo($request->user()), 404);

        return $project;
    }

    /** Open follow-ups assigned to me, or every follow-up of one project. */
    public function followUps(Request $request)
    {
        $filters = $request->validate(['project_id' => ['nullable', 'integer']]);
        $user = $request->user();

        if (isset($filters['project_id'])) {
            $project = $this->project($request, Project::findOrFail($filters['project_id']));
            $items = $project->followUps()->with(['assignee:id,name', 'creator:id,name', 'project:id,name'])
                ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
                ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderByDesc('id')
                ->limit(200)->get();
        } else {
            $items = FollowUp::open()->where('assigned_to', $user->id)
                ->with(['assignee:id,name', 'creator:id,name', 'project'])
                ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')
                ->limit(200)->get()
                ->filter(fn (FollowUp $followUp) => $followUp->project?->isAccessibleTo($user))->values();
        }

        return response()->json(['data' => $items->map(fn (FollowUp $f) => $this->followUp($f, $user))]);
    }

    /** Who a follow-up on this project can be given to, and whether I may add one. */
    public function followUpOptions(Request $request, Project $project, FollowUpService $service)
    {
        $project = $this->project($request, $project);

        return response()->json(['data' => [
            'can_add' => $service->canAdd($request->user()),
            'assignees' => $service->assignable($project)->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])->values(),
        ]]);
    }

    public function storeFollowUp(Request $request, Project $project, FollowUpService $service)
    {
        $project = $this->project($request, $project);
        $followUp = $service->create($request->user(), $project, $request->only(['title', 'notes', 'assigned_to', 'due_date', 'boq_id', 'client_reference']));

        return response()->json(['data' => $this->followUp($followUp->fresh(['assignee', 'creator', 'project']), $request->user())],
            $followUp->wasRecentlyCreated ? 201 : 200);
    }

    /** Mark done or reopen; sending the same status again is harmless. */
    public function followUpStatus(Request $request, FollowUp $followUp, FollowUpService $service)
    {
        abort_unless($followUp->project?->isAccessibleTo($request->user()), 404);
        $data = $request->validate(['status' => ['required', 'in:open,done']]);
        $service->setDone($request->user(), $followUp, $data['status'] === FollowUp::DONE);

        return response()->json(['data' => $this->followUp($followUp->fresh(['assignee', 'creator', 'project']), $request->user())]);
    }

    public function notes(Request $request, Project $project)
    {
        $project = $this->project($request, $project);
        $notes = Comment::where('project_id', $project->id)->whereNull('boq_id')
            ->with(['user:id,name', 'photos:id,comment_id'])
            ->latest()->paginate(20);

        return response()->json([
            'data' => collect($notes->items())->map(fn (Comment $c) => $this->note($c, $request)),
            'meta' => ['current_page' => $notes->currentPage(), 'last_page' => $notes->lastPage()],
        ]);
    }

    public function storeNote(Request $request, Project $project, CommentService $service)
    {
        $project = $this->project($request, $project);
        $comment = $service->post($request->user(), $project, null, (string) $request->input('body', ''), $request->input('client_reference'));

        return response()->json(['data' => $this->note($comment->load(['user:id,name', 'photos:id,comment_id']), $request)],
            $comment->wasRecentlyCreated ? 201 : 200);
    }

    public function storeNotePhoto(Request $request, Comment $comment, CommentPhotoService $photos)
    {
        abort_unless($comment->project?->isAccessibleTo($request->user()), 404);
        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:20480']]);
        $photo = $photos->store($request->user(), $comment, $request->file('file'));

        return response()->json(['data' => ['id' => $photo->id, 'url' => route('api.v1.note-photos.show', $photo)]],
            $photo->wasRecentlyCreated ? 201 : 200);
    }

    public function notePhoto(Request $request, CommentPhoto $photo, CommentPhotoService $photos)
    {
        return $photos->response($request->user(), $photo);
    }

    private function followUp(FollowUp $f, $user): array
    {
        return [
            'id' => $f->id,
            'project_id' => $f->project_id,
            'project_name' => $f->project?->name,
            'boq_id' => $f->boq_id,
            'title' => $f->title,
            'notes' => $f->notes,
            'assigned_to' => $f->assignee ? ['id' => $f->assignee->id, 'name' => $f->assignee->name] : null,
            'created_by' => $f->creator ? ['id' => $f->creator->id, 'name' => $f->creator->name] : null,
            'due_date' => $f->due_date?->toDateString(),
            'status' => $f->status,
            'overdue' => $f->isOverdue(),
            'completed_at' => $f->completed_at?->toIso8601String(),
            'can_update' => $f->canBeUpdatedBy($user),
        ];
    }

    private function note(Comment $c, Request $request): array
    {
        return [
            'id' => $c->id,
            'body' => $c->body,
            'author' => $c->user ? ['id' => $c->user->id, 'name' => $c->user->name] : null,
            'created_at' => $c->created_at?->toIso8601String(),
            'photos' => $c->photos->map(fn (CommentPhoto $p) => ['id' => $p->id, 'url' => route('api.v1.note-photos.show', $p)])->values(),
            'can_delete' => app(CommentService::class)->canDelete($request->user(), $c),
        ];
    }
}
