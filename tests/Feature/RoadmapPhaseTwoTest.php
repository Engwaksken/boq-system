<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Show as BoqShow;
use App\Livewire\Dashboard;
use App\Livewire\HardwarePrices\Index as PricesIndex;
use App\Livewire\Projects\FollowUps;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\FollowUp;
use App\Models\HardwarePrice;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\BoqExtractionService;
use App\Services\PriceMatchingService;
use App\Services\TodayQueue;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Dismiss/defer on the Today queue, follow-ups, bookmarked prices, bulk rate
 * adjustment and protection of approved BOQ rates.
 */
class RoadmapPhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function user(Organisation $organisation, string $role = 'administrator'): User
    {
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $user->roles()->attach(Role::where('slug', $role)->value('id'), ['organisation_id' => $organisation->id]);

        return $user;
    }

    private function project(User $user, array $attributes = []): Project
    {
        return Project::factory()->create(array_merge([
            'organisation_id' => $user->organisation_id,
            'user_id' => $user->id,
            'status' => 'active',
            'expected_completion_date' => now()->addDays(60)->toDateString(),
        ], $attributes));
    }

    private function boq(User $user): Boq
    {
        return Boq::factory()->create(['organisation_id' => $user->organisation_id, 'project_id' => $this->project($user)->id, 'currency' => 'UGX']);
    }

    // --- Today queue: dismiss and defer -------------------------------------------

    public function test_deferred_entry_is_hidden_until_its_date(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user, ['expected_completion_date' => null]);

        Livewire::actingAs($user)->test(Dashboard::class)->call('deferEntry', 'no-date', 1);
        $this->assertNull(app(TodayQueue::class)->for($user)->firstWhere('key', 'no-date'));

        $this->travel(2)->days();
        $this->assertNotNull(app(TodayQueue::class)->for($user)->firstWhere('key', 'no-date'));
    }

    public function test_dismissal_needs_a_reason_and_returns_when_new_work_arrives(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user, ['expected_completion_date' => null]);

        Livewire::actingAs($user)->test(Dashboard::class)
            ->call('startDismiss', 'no-date')
            ->call('confirmDismiss')
            ->assertHasErrors('dismissReason')
            ->set('dismissReason', 'Client has not set dates yet')
            ->call('confirmDismiss')
            ->assertHasNoErrors();

        $this->assertNull(app(TodayQueue::class)->for($user)->firstWhere('key', 'no-date'));
        $this->assertDatabaseHas('today_queue_snoozes', ['user_id' => $user->id, 'entry_key' => 'no-date', 'reason' => 'Client has not set dates yet']);

        // Another project without a date: the entry comes back.
        $this->project($user, ['expected_completion_date' => null]);
        $this->assertSame(2, app(TodayQueue::class)->for($user)->firstWhere('key', 'no-date')['count']);
    }

    public function test_snoozes_are_per_user_and_keys_are_validated(): void
    {
        $org = Organisation::factory()->create();
        $first = $this->user($org);
        $second = $this->user($org);
        $this->project($first, ['expected_completion_date' => null]);

        Livewire::actingAs($first)->test(Dashboard::class)->call('deferEntry', 'no-date', 7);
        $this->assertNotNull(app(TodayQueue::class)->for($second)->firstWhere('key', 'no-date'));

        Livewire::actingAs($first)->test(Dashboard::class)->call('deferEntry', 'bogus', 1)->assertStatus(422);
        Livewire::actingAs($first)->test(Dashboard::class)->call('deferEntry', 'no-date', 30)->assertStatus(422);
    }

    // --- Follow-ups ----------------------------------------------------------------

    public function test_follow_ups_can_be_assigned_to_project_members_only_and_appear_in_today(): void
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org);
        $member = $this->user($org, 'user');
        $outsider = $this->user($org, 'user');
        $project = $this->project($admin);
        $project->assignments()->create(['user_id' => $member->id, 'role' => 'site-engineer', 'assigned_by' => $admin->id]);

        Livewire::actingAs($admin)->test(FollowUps::class, ['project' => $project])
            ->call('openForm')
            ->set('form.title', 'Confirm steel prices')
            ->set('form.assigned_to', (string) $outsider->id)
            ->call('save')
            ->assertHasErrors('form.assigned_to')
            ->set('form.assigned_to', (string) $member->id)
            ->set('form.due_date', now()->subDay()->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $followUp = FollowUp::sole();
        $this->assertSame($member->id, $followUp->assigned_to);
        $this->assertTrue($followUp->isOverdue());

        $entry = app(TodayQueue::class)->for($member)->firstWhere('key', 'follow-ups');
        $this->assertSame(1, $entry['count']);
        $this->assertSame(TodayQueue::BLOCKING, $entry['severity']);
        $this->assertNull(app(TodayQueue::class)->for($admin)->firstWhere('key', 'follow-ups'));

        // The assignee can mark it done, which removes it from their queue.
        Livewire::actingAs($member)->test(FollowUps::class, ['project' => $project])->call('toggleDone', $followUp->id);
        $this->assertSame(FollowUp::DONE, $followUp->fresh()->status);
        $this->assertSame($member->id, $followUp->fresh()->completed_by);
        $this->assertNull(app(TodayQueue::class)->for($member)->firstWhere('key', 'follow-ups'));
    }

    public function test_follow_ups_respect_project_access_and_edit_rights(): void
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org);
        $member = $this->user($org, 'site-engineer');
        $project = $this->project($admin);
        $followUp = $project->followUps()->create(['title' => 'Call supplier', 'assigned_to' => $admin->id, 'created_by' => $admin->id]);

        // Not assigned to the project at all.
        Livewire::actingAs($member)->test(FollowUps::class, ['project' => $project])->assertForbidden();

        // Assigned, but without projects.edit: may not add or close others' follow-ups.
        $project->assignments()->create(['user_id' => $member->id, 'role' => 'site-engineer', 'assigned_by' => $admin->id]);
        Livewire::actingAs($member)->test(FollowUps::class, ['project' => $project])
            ->call('openForm')->assertForbidden();
        Livewire::actingAs($member)->test(FollowUps::class, ['project' => $project])
            ->call('toggleDone', $followUp->id)->assertForbidden();
        $this->assertSame(FollowUp::OPEN, $followUp->fresh()->status);
    }

    // --- Bookmarked prices ---------------------------------------------------------

    public function test_price_list_can_show_only_bookmarked_prices(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $kept = HardwarePrice::factory()->create(['item_name' => 'Cement 50kg']);
        HardwarePrice::factory()->create(['item_name' => 'Iron sheets']);
        $user->hardwareBookmarks()->create(['hardware_price_id' => $kept->id, 'location' => 'Any location']);

        Livewire::actingAs($user)->withQueryParams(['bookmarked' => true])->test(PricesIndex::class)
            ->assertSee('Cement 50kg')
            ->assertDontSee('Iron sheets');
    }

    // --- Bulk rate adjustment ------------------------------------------------------

    public function test_bulk_adjustment_previews_then_marks_rates_reviewed_and_skips_approved(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boq($user);
        $open = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => 1000, 'reviewed_rate' => null, 'approved_rate' => null, 'status' => 'pending']);
        $approved = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => 1000, 'reviewed_rate' => 900, 'approved_rate' => 900, 'status' => 'approved']);
        $noRate = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => null, 'original_rate' => null, 'reviewed_rate' => null, 'approved_rate' => null, 'status' => 'pending']);

        $component = Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->set('selected', [(string) $open->id, (string) $approved->id, (string) $noRate->id])
            ->call('openBulkAdjust')
            ->set('adjustPercent', '10');

        $preview = $component->viewData('adjustPreview');
        $this->assertSame([['id' => $open->id, 'old' => 1000.0, 'new' => 1100.0]],
            array_map(fn ($c) => ['id' => $c['id'], 'old' => $c['old'], 'new' => $c['new']], $preview['changes']));
        $this->assertSame(2, $preview['skipped']);
        $this->assertNull($open->fresh()->reviewed_rate); // preview saves nothing

        $component->call('bulkAdjust')->assertHasNoErrors();

        $this->assertEquals(1100, $open->fresh()->reviewed_rate);
        $this->assertSame('reviewed', $open->fresh()->status);
        $this->assertEquals(900, $approved->fresh()->approved_rate);
    }

    public function test_bulk_adjustment_rejects_out_of_range_percentages(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boq($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => 1000, 'status' => 'pending']);

        Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->set('selected', [(string) $item->id])
            ->call('openBulkAdjust')
            ->set('adjustPercent', '-95')
            ->call('bulkAdjust')
            ->assertHasErrors('adjustPercent');
    }

    // --- Approved rates are protected ----------------------------------------------

    public function test_reimporting_a_boq_with_approved_items_is_refused(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boq($user);
        $boq->update(['source_type' => 'excel']);
        BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'approved', 'approved_rate' => 500]);

        $this->expectException(ValidationException::class);
        app(BoqExtractionService::class)->extract($boq);
    }

    public function test_catalogue_price_cannot_replace_an_approved_rate(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boq($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'approved', 'approved_rate' => 500, 'currency' => 'UGX']);
        $price = HardwarePrice::factory()->create(['price' => 800, 'currency' => 'UGX']);

        try {
            app(PriceMatchingService::class)->applyManualPrice($item, $price, $user->id);
            $this->fail('An approved item was re-priced.');
        } catch (ValidationException) {
        }
        $this->assertEquals(500, $item->fresh()->approved_rate);

        Sanctum::actingAs($user);
        $this->postJson("/api/v1/boq-items/{$item->id}/apply-price", ['hardware_price_id' => $price->id])
            ->assertStatus(422);
        $this->assertEquals(500, $item->fresh()->approved_rate);
        $this->assertSame('approved', $item->fresh()->status);
    }

    public function test_not_approved_scope_excludes_only_approved_items(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boq($user);
        BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'approved', 'approved_rate' => 500]);
        $open = BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'pending']);

        $this->assertSame([$open->id], $boq->items()->notApproved()->pluck('id')->all());
    }
}
