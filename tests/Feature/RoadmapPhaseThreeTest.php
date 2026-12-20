<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Activity as BoqActivity;
use App\Livewire\Boqs\Show as BoqShow;
use App\Livewire\Comments;
use App\Livewire\Dashboard;
use App\Livewire\HardwarePrices\Changes;
use App\Livewire\HardwarePrices\Compare;
use App\Livewire\HardwarePrices\Index as PricesIndex;
use App\Livewire\Projects\FollowUps;
use App\Livewire\Projects\Index as ProjectsIndex;
use App\Livewire\Reports\Actions as ActionsReport;
use App\Livewire\Reports\Adoption;
use App\Livewire\Reports\ProjectSummary;
use App\Models\AuditLog;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\Comment;
use App\Models\FollowUp;
use App\Models\HardwarePrice;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AdoptionMetrics;
use App\Services\BoqEstimateImporter;
use App\Services\BoqRevisionService;
use App\Services\HardwarePriceCsvImporter;
use App\Services\OnboardingService;
use App\Services\PriceMatchingService;
use App\Support\ErrorAlerts;
use App\Support\Units;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Remaining roadmap items: zero rates, review impact and clarification, edit
 * conflicts, revisions, trusted prices and comparison, imports with preview,
 * exports, reports, comments, onboarding, adoption metrics and error alerts.
 */
class RoadmapPhaseThreeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function user(Organisation $organisation, string $role = 'administrator', array $attributes = []): User
    {
        $user = User::factory()->create(['organisation_id' => $organisation->id] + $attributes);
        $user->roles()->attach(Role::where('slug', $role)->value('id'), ['organisation_id' => $organisation->id]);

        return $user;
    }

    private function boqFor(User $user, array $project = []): Boq
    {
        $project = Project::factory()->create(array_merge(['organisation_id' => $user->organisation_id, 'user_id' => $user->id, 'status' => 'active'], $project));

        return Boq::factory()->create(['organisation_id' => $user->organisation_id, 'project_id' => $project->id, 'currency' => 'UGX', 'owner_id' => $user->id]);
    }

    // --- Zero rates and manual overrides ------------------------------------------------

    public function test_zero_suggestion_is_not_a_price_and_a_nil_manual_rate_needs_a_reason(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => 0, 'status' => 'pending', 'reviewed_rate' => null, 'approved_rate' => null]);

        $component = Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->call('startReview', $item->id)
            ->call('reviewUsingSuggested', $item->id)
            ->assertHasErrors('review');

        $component->set('manualRate', '0')->set('reviewNotes', '')->call('reviewItem', $item->id)->assertHasErrors('reviewNotes')
            ->set('reviewNotes', 'Provided free by the client')->call('reviewItem', $item->id)->assertHasNoErrors();

        $this->assertSame('0.00', $item->fresh()->reviewed_rate);
        $this->assertSame('reviewed', $item->fresh()->status);
    }

    public function test_estimates_template_escapes_formula_like_descriptions(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        BoqItem::factory()->create(['boq_id' => $boq->id, 'description' => '=HYPERLINK("http://bad")']);

        $csv = app(BoqEstimateImporter::class)->template($boq);

        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    // --- Review: impact, clarification, edit conflicts -----------------------------------

    public function test_review_shows_impact_and_clarification_creates_a_follow_up(): void
    {
        $org = Organisation::factory()->create();
        $user = $this->user($org);
        $boq = $this->boqFor($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'quantity' => 10, 'ai_suggested_rate' => 100, 'reviewed_rate' => null, 'approved_rate' => null, 'status' => 'pending']);

        $component = Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->call('startReview', $item->id)
            ->set('manualRate', '120');

        $impact = $component->viewData('reviewImpact');
        $this->assertEquals(1000, $impact['line_current']);
        $this->assertEquals(1200, $impact['line_new']);
        $this->assertEquals($impact['boq_current'] + 200, $impact['boq_new']);

        $component->set('showClarify', true)->set('clarifyReason', 'Supply only or supply and fix?')
            ->call('requestClarification', $item->id)->assertHasNoErrors();

        $followUp = FollowUp::sole();
        $this->assertSame($boq->id, $followUp->boq_id);
        $this->assertStringContainsString('Supply only', $followUp->notes);
        $this->assertDatabaseHas('audit_logs', ['action' => 'boq_item.clarification_requested', 'reference' => 'boq:'.$boq->id]);
    }

    public function test_a_review_saved_by_someone_else_is_not_overwritten(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'ai_suggested_rate' => 100, 'status' => 'pending']);

        $component = Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])->call('startReview', $item->id);

        $this->travel(5)->seconds();
        $item->update(['reviewed_rate' => 95, 'status' => 'reviewed', 'notes' => 'colleague']);

        $component->set('manualRate', '110')->set('reviewNotes', 'mine')->call('reviewItem', $item->id)->assertHasErrors('manualRate');
        $this->assertEquals(95, $item->fresh()->reviewed_rate);
    }

    // --- Activity and revisions ------------------------------------------------------------

    public function test_approval_is_recorded_and_shown_in_the_boq_activity(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'reviewed_rate' => 100, 'status' => 'reviewed']);

        $this->actingAs($user);
        $item->update(['approved_rate' => 100, 'status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now()]);

        Livewire::actingAs($user)->test(BoqActivity::class, ['boq' => $boq])
            ->assertSee('Item approved')
            ->assertSee($user->name);
    }

    public function test_a_revision_copies_the_boq_and_leaves_the_approved_version_untouched(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        $boq->update(['version' => '1.0', 'status' => 'approved']);
        $approved = BoqItem::factory()->create(['boq_id' => $boq->id, 'quantity' => 2, 'reviewed_rate' => 50, 'approved_rate' => 50, 'amount' => 100, 'status' => 'approved']);

        Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->call('openRevision')->set('revisionReason', 'Client added a floor')->call('createRevision')->assertHasNoErrors();

        $revision = Boq::where('id', '!=', $boq->id)->sole();
        $this->assertSame('2.0', $revision->version);
        $this->assertSame($boq->id, $revision->metadata['revision_of']);
        $copy = $revision->items()->sole();
        $this->assertSame('reviewed', $copy->status);
        $this->assertEquals(50, $copy->reviewed_rate);
        $this->assertNull($copy->approved_rate);

        $this->assertSame('approved', $approved->fresh()->status);
        $this->assertEquals(50, $approved->fresh()->approved_rate);
        $this->assertSame($revision->id, $boq->fresh()->metadata['superseded_by']);

        $this->expectException(ValidationException::class);
        app(BoqRevisionService::class)->create($boq->fresh(), $user, 'again');
    }

    // --- Trusted prices and comparison -----------------------------------------------------

    public function test_units_convert_like_for_like_and_bags_use_their_specification(): void
    {
        $this->assertSame(1000.0, Units::basis('t')['factor']);
        $this->assertSame('mass', Units::basis('kgs')['family']);
        $bag = Units::basis('bags', 'OPC 42.5N 50kg');
        $this->assertSame(50.0, $bag['factor']);
        $this->assertStringContainsString('50 kg', $bag['assumption']);
        $this->assertNull(Units::basis('bag', 'no size given'));
        $this->assertNull(Units::basis('lot'));
    }

    public function test_comparison_ranks_only_like_for_like_offers(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $bag = HardwarePrice::factory()->create(['item_name' => 'Cement bag', 'unit' => 'bag', 'specification' => '50kg', 'price' => 40000, 'currency' => 'UGX', 'tax_inclusive' => true]);
        $tonne = HardwarePrice::factory()->create(['item_name' => 'Cement bulk', 'unit' => 't', 'price' => 700000, 'currency' => 'UGX', 'tax_inclusive' => true]);
        $usd = HardwarePrice::factory()->create(['item_name' => 'Cement import', 'unit' => 'kg', 'price' => 0.2, 'currency' => 'USD', 'tax_inclusive' => true]);
        $lot = HardwarePrice::factory()->create(['item_name' => 'Cement lot', 'unit' => 'lot', 'price' => 1, 'currency' => 'UGX', 'tax_inclusive' => true]);

        Sanctum::actingAs($user);
        $data = $this->postJson('/api/v1/hardware-prices/compare', ['ids' => [$bag->id, $tonne->id, $usd->id, $lot->id]])
            ->assertOk()->json('data');

        $items = collect($data['items'])->keyBy('id');
        $this->assertTrue($items[$bag->id]['comparable']);
        $this->assertTrue($items[$tonne->id]['comparable']);
        $this->assertFalse($items[$usd->id]['comparable']);
        $this->assertStringContainsString('currency', $items[$usd->id]['comparison_note']);
        $this->assertFalse($items[$lot->id]['comparable']);
        $this->assertEquals(800, $items[$bag->id]['unit_price']);  // 40,000 / 50 kg
        $this->assertEquals(700, $items[$tonne->id]['unit_price']); // 700,000 / 1,000 kg
        $this->assertSame($tonne->id, $data['summary']['lowest_price']); // cheaper per kg, though dearer per unit
        $this->assertSame('kg', $data['summary']['basis']['unit']);
    }

    public function test_ai_collected_prices_wait_for_review_before_pricing_boqs(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user);
        $item = BoqItem::factory()->create(['boq_id' => $boq->id, 'description' => 'Cement', 'currency' => 'UGX']);
        $pending = HardwarePrice::factory()->create(['item_name' => 'Cement', 'currency' => 'UGX', 'review_status' => HardwarePrice::REVIEW_PENDING, 'organisation_id' => $user->organisation_id]);

        $candidates = fn () => app(PriceMatchingService::class)->searchForManualMatch($item, 'Cement')->pluck('id')->all();
        $this->assertNotContains($pending->id, $candidates());

        Livewire::actingAs($user)->test(PricesIndex::class)
            ->set('status', 'review')->assertSee('Cement')
            ->set('selected', [(string) $pending->id])->call('bulkVerify');

        $this->assertSame(HardwarePrice::REVIEW_VERIFIED, $pending->fresh()->review_status);
        $this->assertContains($pending->id, $candidates());
    }

    public function test_stale_and_missing_details_are_flagged(): void
    {
        $old = HardwarePrice::factory()->create(['fetched_at' => now()->subDays(200), 'last_verified_at' => null, 'valid_until' => null]);
        $expired = HardwarePrice::factory()->create(['valid_until' => now()->subDay()]);
        $fresh = HardwarePrice::factory()->create(['fetched_at' => now(), 'valid_until' => now()->addMonth(), 'tax_inclusive' => true, 'delivery_terms' => 'Site', 'location' => 'Kampala', 'supplier' => 'A']);

        $this->assertTrue($old->isStale());
        $this->assertTrue($expired->isStale());
        $this->assertFalse($fresh->isStale());
        $this->assertContains('tax basis', $old->missingDetails());
        $this->assertSame([], $fresh->missingDetails());
    }

    public function test_adding_a_near_duplicate_price_asks_for_confirmation(): void
    {
        $user = $this->user(Organisation::factory()->create());
        HardwarePrice::factory()->create(['organisation_id' => $user->organisation_id, 'item_name' => 'Portland Cement 42.5N', 'unit' => 'bag', 'supplier' => 'Hima', 'location' => 'Kampala']);

        $component = Livewire::actingAs($user)->test(PricesIndex::class)->call('createPrice')
            ->set('form.item_name', 'Portland cement 42.5 N')->set('form.category', 'Cement')->set('form.unit', 'bag')->set('form.supplier', 'Hima')
            ->set('form.location', 'Kampala')->set('form.price', '39000')->set('form.currency', 'UGX')
            ->call('save');

        $this->assertNotEmpty($component->get('possibleDuplicates'));
        $this->assertSame(1, HardwarePrice::count());

        $component->call('save');
        $this->assertSame(2, HardwarePrice::count());
    }

    public function test_price_changes_separate_new_and_unavailable_and_count_since_last_visit(): void
    {
        $user = $this->user(Organisation::factory()->create(), 'administrator', ['price_changes_seen_at' => now()->subDays(3)]);
        HardwarePrice::factory()->create(['previous_price' => 90, 'price' => 100, 'price_change' => 10, 'price_change_percent' => 11.1, 'price_changed_at' => now()->subDay()]);
        HardwarePrice::factory()->create(['previous_price' => null, 'price_change' => null]);
        HardwarePrice::factory()->create(['is_active' => false]);

        $component = Livewire::actingAs($user)->test(Changes::class)->assertSet('sinceLastVisit', 1);
        $counts = $component->viewData('kindCounts');
        $this->assertSame(1, $counts['changed']);
        $this->assertSame(1, $counts['unavailable']);
        $this->assertGreaterThanOrEqual(1, $counts['new']);
        $this->assertNotNull($user->fresh()->price_changes_seen_at);
        $this->assertTrue($user->fresh()->price_changes_seen_at->isToday());
    }

    public function test_comparisons_can_be_saved_and_reloaded(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $a = HardwarePrice::factory()->create(['unit' => 'kg']);
        $b = HardwarePrice::factory()->create(['unit' => 'kg']);

        $this->actingAs($user)->get(route('hardware-prices.show', $a))->assertOk();
        $this->assertDatabaseHas('recent_price_views', ['user_id' => $user->id, 'hardware_price_id' => $a->id]);

        $component = Livewire::actingAs($user)->test(Compare::class)
            ->set('selectedIds', [(string) $a->id, (string) $b->id])
            ->set('saveName', 'Cement')->call('saveComparison')->assertHasNoErrors()
            ->set('selectedIds', []);
        $saved = \Illuminate\Support\Facades\DB::table('saved_comparisons')->sole();

        $component->call('loadComparison', $saved->id)->assertSet('selectedIds', [(string) $a->id, (string) $b->id]);
    }

    // --- Imports -------------------------------------------------------------------------

    public function test_price_csv_import_previews_without_saving_and_skips_unticked_rows(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $csv = "item_name,category,price,currency,supplier,unit\nCement,Cement,38000,UGX,Hima,bag\nSand,Aggregates,90000,UGX,Quarry,t\nBad,Other,abc,UGX,X,kg\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('prices.csv', $csv);

        $component = Livewire::actingAs($user)->test(PricesIndex::class)->call('openImport')
            ->set('csvFile', $file)->call('previewCsv')->assertHasNoErrors();

        $preview = $component->get('importPreview');
        $this->assertSame(2, $preview['created']);
        $this->assertCount(1, $preview['errors']);
        $this->assertSame(0, HardwarePrice::count());

        $component->set('skipRows', [3])->call('importCsv');
        $this->assertSame(['Cement'], HardwarePrice::pluck('item_name')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'import.completed']);

        $this->assertStringContainsString('row,item_name,column,error', HardwarePriceCsvImporter::errorsCsv($preview['errors']));
    }

    // --- Exports and reports -------------------------------------------------------------

    public function test_exports_offer_excel_and_list_the_filters_used(): void
    {
        $user = $this->user(Organisation::factory()->create());
        Project::factory()->create(['organisation_id' => $user->organisation_id, 'user_id' => $user->id, 'expected_completion_date' => now()->subDay(), 'status' => 'active']);

        Livewire::actingAs($user)->withQueryParams(['filter' => 'overdue'])->test(ProjectsIndex::class)
            ->assertSee("exportTables('xlsx')", false)
            ->call('exportTables', 'xlsx')->assertFileDownloaded();

        $component = new ProjectsIndex;
        $component->filter = 'overdue';
        $method = new \ReflectionMethod($component, 'appliedFilters');
        $this->assertSame(['Filter' => 'overdue'], $method->invoke($component));
    }

    public function test_project_summary_and_action_reports(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $boq = $this->boqFor($user, ['name' => 'Kira School', 'expected_completion_date' => now()->subDays(2)]);
        BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'approved', 'approved_rate' => 10, 'hardware_price_id' => null]);
        BoqItem::factory()->create(['boq_id' => $boq->id, 'status' => 'pending']);
        $boq->project->followUps()->create(['title' => 'Call supplier', 'assigned_to' => $user->id, 'created_by' => $user->id, 'due_date' => now()->subDay()]);

        $row = Livewire::actingAs($user)->test(ProjectSummary::class)->viewData('rows')->first();
        $this->assertSame('Kira School', $row['name']);
        $this->assertSame('50%', $row['review_progress']);
        $this->assertSame(1, $row['pending']);
        $this->assertSame(1, $row['open_follow_ups']);
        $this->assertSame(__('Overdue'), $row['deadline']);

        $types = Livewire::actingAs($user)->test(ActionsReport::class)->viewData('rows')->pluck('type')->all();
        $this->assertContains(__('Follow-up'), $types);
        $this->assertContains(__('Project deadline'), $types);
        $this->assertContains(__('BOQ review'), $types);

        $overdue = Livewire::actingAs($user)->withQueryParams(['overdueOnly' => true])->test(ActionsReport::class)->viewData('rows');
        $this->assertTrue($overdue->every('overdue'));
    }

    // --- Comments, follow-up handover, onboarding ----------------------------------------

    public function test_mentions_notify_project_members_only(): void
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org, 'administrator', ['name' => 'Alice Admin']);
        $member = $this->user($org, 'site-engineer', ['name' => 'Jane Site']);
        $outsider = $this->user($org, 'site-engineer', ['name' => 'Omar Out']);
        $boq = $this->boqFor($admin);
        $boq->project->assignments()->create(['user_id' => $member->id, 'role' => 'site-engineer', 'assigned_by' => $admin->id]);

        Livewire::actingAs($admin)->test(Comments::class, ['project' => $boq->project])
            ->set('body', '@Jane Site and @Omar Out please check the rates')->call('post')->assertHasNoErrors();

        $comment = Comment::sole();
        $this->assertSame([$member->id], $comment->mentions);
        $this->assertSame(1, UserNotification::where('user_id', $member->id)->count());
        $this->assertSame(0, UserNotification::where('user_id', $outsider->id)->count());

        Livewire::actingAs($outsider)->test(Comments::class, ['project' => $boq->project])->assertForbidden();
    }

    public function test_a_follow_up_can_be_handed_over_and_the_new_owner_is_notified(): void
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org);
        $other = $this->user($org);
        $project = Project::factory()->create(['organisation_id' => $org->id, 'user_id' => $admin->id]);
        $followUp = $project->followUps()->create(['organisation_id' => $org->id, 'title' => 'Order steel', 'assigned_to' => $admin->id, 'created_by' => $admin->id]);

        Livewire::actingAs($admin)->test(FollowUps::class, ['project' => $project])
            ->call('editFollowUp', $followUp->id)
            ->set('form.assigned_to', (string) $other->id)->set('form.due_date', now()->addDays(2)->toDateString())
            ->call('save')->assertHasNoErrors();

        $this->assertSame($other->id, $followUp->fresh()->assigned_to);
        $this->assertSame(1, UserNotification::where('user_id', $other->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.reassigned', 'reference' => 'project:'.$project->id]);
    }

    public function test_getting_started_checklist_and_sample_project(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $steps = collect(app(OnboardingService::class)->checklist($user));
        $this->assertFalse($steps->firstWhere('key', 'project')['done']);

        Livewire::actingAs($user)->test(Dashboard::class)
            ->assertSee('Getting started')
            ->call('createSampleProject');

        $project = Project::where('code', 'like', 'SAMPLE-%')->sole();
        $this->assertSame(5, $project->boqs()->sole()->items()->count());
        $steps = collect(app(OnboardingService::class)->checklist($user));
        $this->assertTrue($steps->firstWhere('key', 'project')['done']);
        $this->assertTrue($steps->firstWhere('key', 'price')['done']);

        Livewire::actingAs($user)->test(Dashboard::class)->call('createSampleProject');
        $this->assertSame(1, Project::where('code', 'like', 'SAMPLE-%')->count());
    }

    // --- Adoption metrics and operations --------------------------------------------------

    public function test_adoption_metrics_use_recorded_work(): void
    {
        $org = Organisation::factory()->create();
        $user = $this->user($org);
        $project = Project::factory()->create(['organisation_id' => $org->id, 'user_id' => $user->id]);
        $followUp = $project->followUps()->create(['organisation_id' => $org->id, 'title' => 'A', 'assigned_to' => $user->id, 'created_by' => $user->id]);
        $this->travel(10)->hours();
        $followUp->update(['status' => FollowUp::DONE, 'completed_at' => now(), 'completed_by' => $user->id]);

        $rows = collect(app(AdoptionMetrics::class)->forOrganisation($org->id, 30))->keyBy('key');
        $this->assertSame('10 hours', $rows['resolution_hours']['value']);

        Livewire::actingAs($user)->test(Adoption::class)->assertSee('Resolution time');
        Livewire::actingAs($this->user($org, 'site-engineer'))->test(Adoption::class)->assertForbidden();
    }

    public function test_error_alerts_are_emailed_once_in_production(): void
    {
        config(['mail.default' => 'array', 'boqs.error_alert_email' => 'ops@example.test']);
        $this->app['env'] = 'production';

        $sameError = fn () => new \RuntimeException('Boom'); // same type and line each time
        ErrorAlerts::report($sameError());
        ErrorAlerts::report($sameError());
        ErrorAlerts::report(new ValidationException(validator([], [])));

        $this->app['env'] = 'testing';
        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('ops@example.test', $messages->first()->getOriginalMessage()->getTo()[0]->getAddress());
    }
}
