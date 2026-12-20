<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Show;
use App\Models\AuditLog;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\Organisation;
use App\Models\Permission;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Editing BOQ items directly in the items table. */
class BoqInlineEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_quantity_description_unit_and_code_save_in_place(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $item = $this->item($boq, ['quantity' => 2, 'original_rate' => 50, 'amount' => 100]);

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $item->id, 'quantity', '1,250.5', $item->updated_at->toIso8601String())
            ->assertReturned(['ok' => true])
            ->call('saveInline', $item->id, 'description', '  Concrete C25 to slab  ')
            ->assertReturned(['ok' => true])
            ->call('saveInline', $item->id, 'unit', 'm3')
            ->assertReturned(['ok' => true])
            ->call('saveInline', $item->id, 'item_code', 'A.1.2')
            ->assertReturned(['ok' => true]);

        $item->refresh();
        $this->assertSame('1250.5000', $item->quantity);
        $this->assertSame('62525.00', $item->amount, 'an unpriced row keeps quantity × original rate');
        $this->assertSame('Concrete C25 to slab', $item->description);
        $this->assertSame('m3', $item->unit);
        $this->assertSame('A.1.2', $item->item_code);
        $this->assertSame(4, AuditLog::where('action', 'boq_item.edited')->where('reference', 'boq:'.$boq->id)->count());
    }

    public function test_numbers_are_read_in_the_users_number_format(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $user->forceFill(['display_preferences' => ['number_format' => '1.234,56']])->save();
        $item = $this->item($boq);

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $item->id, 'quantity', '1.250,5')
            ->assertReturned(['ok' => true]);

        $this->assertSame('1250.5000', $item->fresh()->quantity);
    }

    public function test_invalid_values_come_back_as_a_message_and_are_not_saved(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $item = $this->item($boq, ['quantity' => 3]);

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $item->id, 'quantity', 'abc')
            ->assertReturned(fn ($result) => $result['ok'] === false && str_contains($result['message'], 'quantity'))
            ->call('saveInline', $item->id, 'description', '')
            ->assertReturned(fn ($result) => $result['ok'] === false);

        $this->assertSame('3.0000', $item->fresh()->quantity);
    }

    public function test_approved_items_and_changes_by_someone_else_are_refused(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $approved = $this->item($boq, ['status' => 'approved', 'approved_rate' => 50, 'quantity' => 1]);
        $item = $this->item($boq, ['quantity' => 1]);
        $shownVersion = $item->updated_at->toIso8601String();
        $this->travel(5)->seconds();
        $item->update(['unit' => 'kg']); // someone else saved after the table was shown

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $approved->id, 'quantity', '9')
            ->assertReturned(fn ($result) => $result['ok'] === false && str_contains($result['message'], 'revision'))
            ->call('saveInline', $item->id, 'quantity', '9', $shownVersion)
            ->assertReturned(fn ($result) => $result['ok'] === false && str_contains($result['message'], 'Someone else'));

        $this->assertSame('1.0000', $approved->fresh()->quantity);
        $this->assertSame('1.0000', $item->fresh()->quantity);
    }

    public function test_rate_equal_to_the_suggestion_is_reviewed_and_any_other_rate_asks_for_a_reason(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $item = $this->item($boq, ['ai_suggested_rate' => 80]);
        $other = $this->item($boq, ['ai_suggested_rate' => 80]);

        $component = Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $item->id, 'reviewed_rate', '80')
            ->assertReturned(['ok' => true]);

        $this->assertSame('reviewed', $item->fresh()->status);
        $this->assertSame('80.00', $item->fresh()->reviewed_rate);

        $component->call('saveInline', $other->id, 'reviewed_rate', '95')
            ->assertReturned(['ok' => false, 'review' => true])
            ->assertSet('reviewingItemId', $other->id)
            ->assertSet('manualRate', '95')
            ->assertHasErrors('reviewNotes')
            ->set('reviewNotes', 'Supplier quote for site delivery')
            ->call('reviewItem', $other->id)
            ->assertHasNoErrors();

        $this->assertNull($item->fresh()->notes);
        $this->assertSame('95.00', $other->fresh()->reviewed_rate);
        $this->assertSame('Supplier quote for site delivery', $other->fresh()->notes);
    }

    public function test_viewers_cannot_edit_and_do_not_get_editable_cells(): void
    {
        [$user, $boq] = $this->boq(['boq.view']);
        $item = $this->item($boq, ['quantity' => 2]);

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->assertDontSeeHtml('data-inline-cell')
            ->call('saveInline', $item->id, 'quantity', '5')
            ->assertForbidden();

        $this->assertSame('2.0000', $item->fresh()->quantity);

        [$editor, $editableBoq] = $this->boq(['boq.view', 'boq.edit']);
        $this->item($editableBoq);
        $this->item($editableBoq, ['status' => 'approved', 'approved_rate' => 10]);
        Livewire::actingAs($editor)->test(Show::class, ['boq' => $editableBoq])
            ->assertSeeHtml('data-inline-field="quantity"')
            ->assertSee('Enter saves and moves down');
    }

    public function test_only_known_columns_can_be_edited(): void
    {
        [$user, $boq] = $this->boq(['boq.view', 'boq.edit']);
        $item = $this->item($boq);

        Livewire::actingAs($user)->test(Show::class, ['boq' => $boq])
            ->call('saveInline', $item->id, 'approved_rate', '1')
            ->assertStatus(422);

        $this->assertNull($item->fresh()->approved_rate);
    }

    /** @param list<string> $permissions */
    private function boq(array $permissions): array
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        foreach ($permissions as $slug) {
            $user->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'boq']));
        }
        $project = Project::factory()->assignedTo($user)->create(['organisation_id' => $organisation->id, 'user_id' => $user->id]);
        $boq = Boq::factory()->create(['organisation_id' => $organisation->id, 'project_id' => $project->id, 'status' => 'under_review']);

        return [$user, $boq];
    }

    private function item(Boq $boq, array $attributes = []): BoqItem
    {
        return BoqItem::factory()->create(array_merge([
            'boq_id' => $boq->id, 'quantity' => 1, 'original_rate' => 50, 'ai_suggested_rate' => null,
            'reviewed_rate' => null, 'approved_rate' => null, 'amount' => 50, 'status' => 'pending',
            'currency' => 'UGX', 'notes' => null,
        ], $attributes));
    }
}
