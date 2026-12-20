<?php

namespace Tests\Feature;

use App\Livewire\Comments;
use App\Models\Comment;
use App\Models\CommentPhoto;
use App\Models\FollowUp;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** Follow-ups and site notes (project comments with photos) from the mobile app. */
class FieldCaptureApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('private');
        Storage::fake('local');
    }

    private function user(Organisation $organisation, string $role = 'administrator'): User
    {
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $user->roles()->attach(Role::where('slug', $role)->value('id'), ['organisation_id' => $organisation->id]);

        return $user;
    }

    /** @return array{0: User, 1: User, 2: Project} admin, site engineer on the project, project */
    private function team(): array
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org);
        $engineer = $this->user($org, 'site-engineer');
        $project = Project::factory()->create(['organisation_id' => $org->id, 'user_id' => $admin->id, 'status' => 'active']);
        $project->assignments()->create(['user_id' => $engineer->id, 'role' => 'site-engineer', 'assigned_by' => $admin->id]);

        return [$admin, $engineer, $project];
    }

    public function test_a_follow_up_is_created_once_even_when_sent_again(): void
    {
        [$admin, $engineer, $project] = $this->team();
        Sanctum::actingAs($admin);

        $options = $this->getJson("/api/v1/projects/{$project->id}/follow-up-options")->assertOk();
        $this->assertTrue($options->json('data.can_add'));
        $this->assertContains($engineer->id, collect($options->json('data.assignees'))->pluck('id')->all());

        $payload = ['title' => 'Check rebar delivery', 'assigned_to' => $engineer->id,
            'due_date' => now()->addDay()->toDateString(), 'client_reference' => 'm1-abc'];
        $first = $this->postJson("/api/v1/projects/{$project->id}/follow-ups", $payload)->assertCreated();
        $again = $this->postJson("/api/v1/projects/{$project->id}/follow-ups", $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, FollowUp::count());
        $this->assertSame(1, UserNotification::where('user_id', $engineer->id)->count(), 'the assignee is told once');

        // It shows in the engineer's own list and can be closed, twice without harm.
        Sanctum::actingAs($engineer);
        $mine = $this->getJson('/api/v1/follow-ups')->assertOk();
        $this->assertSame(['Check rebar delivery'], collect($mine->json('data'))->pluck('title')->all());
        $this->assertSame($project->name, $mine->json('data.0.project_name'));
        $id = $first->json('data.id');
        $this->postJson("/api/v1/follow-ups/{$id}/status", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
        $this->postJson("/api/v1/follow-ups/{$id}/status", ['status' => 'done'])->assertOk();
        $this->assertSame($engineer->id, FollowUp::find($id)->completed_by);
        $this->assertSame([], $this->getJson('/api/v1/follow-ups')->json('data'));
        $this->assertSame('done', $this->getJson("/api/v1/follow-ups?project_id={$project->id}")->json('data.0.status'));
    }

    public function test_follow_ups_keep_the_same_rights_as_the_project_page(): void
    {
        [$admin, $engineer, $project] = $this->team();
        $followUp = $project->followUps()->create(['title' => 'Call supplier', 'assigned_to' => $admin->id, 'created_by' => $admin->id, 'organisation_id' => $project->organisation_id]);
        $outsider = $this->user($project->organisation, 'site-engineer');

        Sanctum::actingAs($engineer);
        $this->assertFalse($this->getJson("/api/v1/projects/{$project->id}/follow-up-options")->json('data.can_add'));
        $this->postJson("/api/v1/projects/{$project->id}/follow-ups", ['title' => 'x', 'assigned_to' => $engineer->id])->assertForbidden();
        $this->postJson("/api/v1/follow-ups/{$followUp->id}/status", ['status' => 'done'])->assertForbidden();

        Sanctum::actingAs($outsider);
        $this->getJson("/api/v1/follow-ups?project_id={$project->id}")->assertNotFound();
        $this->postJson("/api/v1/follow-ups/{$followUp->id}/status", ['status' => 'done'])->assertNotFound();

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/projects/{$project->id}/follow-ups", ['title' => 'x', 'assigned_to' => $outsider->id])
            ->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $this->assertSame(FollowUp::OPEN, $followUp->fresh()->status);
    }

    public function test_a_site_note_with_photos_is_saved_once_and_shown_on_the_web(): void
    {
        [$admin, $engineer, $project] = $this->team();
        Sanctum::actingAs($engineer);

        $payload = ['body' => "Slab poured on grid C. @{$admin->name} please check the curing.", 'client_reference' => 'note-1'];
        $note = $this->postJson("/api/v1/projects/{$project->id}/notes", $payload)->assertCreated();
        $this->postJson("/api/v1/projects/{$project->id}/notes", $payload)->assertOk()->assertJsonPath('data.id', $note->json('data.id'));
        $this->assertSame(1, Comment::count());
        $this->assertSame(1, UserNotification::where('user_id', $admin->id)->count(), 'the mention notifies once');

        $id = $note->json('data.id');
        $photo = UploadedFile::fake()->image('slab.jpg', 800, 600);
        $this->post("/api/v1/notes/{$id}/photos", ['file' => $photo], ['Accept' => 'application/json'])->assertCreated();
        // The same photo again (lost response) is not stored twice.
        $this->post("/api/v1/notes/{$id}/photos", ['file' => $photo], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(1, CommentPhoto::count());

        $list = $this->getJson("/api/v1/projects/{$project->id}/notes")->assertOk();
        $this->assertSame($engineer->name, $list->json('data.0.author.name'));
        $this->assertCount(1, $list->json('data.0.photos'));
        $stored = CommentPhoto::sole();
        $this->get("/api/v1/note-photos/{$stored->id}")->assertOk()->assertHeader('Content-Type', $stored->mime_type);

        // The web project page shows the photo; only people on the project can open it.
        $this->actingAs($admin);
        Livewire::test(Comments::class, ['project' => $project])->assertSee(route('comment-photos.show', $stored), false);
        $this->get(route('comment-photos.show', $stored))->assertOk();
        $this->actingAs($this->user($project->organisation, 'site-engineer'));
        $this->get(route('comment-photos.show', $stored))->assertNotFound();

        // Deleting the note removes the stored file too.
        $path = $stored->storage_path;
        Storage::disk($stored->storage_disk)->assertExists($path);
        Livewire::actingAs($engineer)->test(Comments::class, ['project' => $project])->call('delete', $id);
        $this->assertSame(0, CommentPhoto::count());
        Storage::disk($stored->storage_disk)->assertMissing($path);
    }

    public function test_only_the_author_adds_photos_and_outsiders_cannot_read_notes(): void
    {
        [$admin, $engineer, $project] = $this->team();
        $comment = Comment::create(['organisation_id' => $project->organisation_id, 'project_id' => $project->id, 'user_id' => $admin->id, 'body' => 'Note']);

        Sanctum::actingAs($engineer);
        $this->post("/api/v1/notes/{$comment->id}/photos", ['file' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertForbidden();

        // Photos only, even for the author.
        Sanctum::actingAs($admin);
        $this->post("/api/v1/notes/{$comment->id}/photos", ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        Sanctum::actingAs($this->user($project->organisation, 'site-engineer'));
        $this->getJson("/api/v1/projects/{$project->id}/notes")->assertNotFound();
        $this->postJson("/api/v1/projects/{$project->id}/notes", ['body' => 'Hi'])->assertNotFound();
        $this->post("/api/v1/notes/{$comment->id}/photos", ['file' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertNotFound();
    }
}
