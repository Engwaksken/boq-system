<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Show as BoqShow;
use App\Livewire\Expenses\Index as ExpensesIndex;
use App\Livewire\HardwarePrices\Index as PricesIndex;
use App\Livewire\Preferences;
use App\Livewire\Shell\GlobalSearch;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\HardwarePrice;
use App\Models\NotificationDelivery;
use App\Models\Organisation;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\MorningBrief;
use App\Services\PriceImpact;
use App\Services\ReceiptExtractionService;
use App\Services\TodayQueue;
use App\Support\Navigation;
use App\Support\RecentItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** Features that make the system worth opening every day. */
class DailyUseTest extends TestCase
{
    use RefreshDatabase;

    /* ---------------------------------------------------------------
     | Supplier price changes on BOQs
     * --------------------------------------------------------------- */

    public function test_items_on_an_old_supplier_price_are_found_and_can_be_updated(): void
    {
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view', 'boq.edit']);
        $price = HardwarePrice::factory()->create(['price' => 120, 'currency' => 'UGX']);
        $stale = $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 100, 'quantity' => 10]);
        $current = $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 120]);
        $approved = $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 100, 'approved_rate' => 100, 'status' => 'approved']);

        $impact = app(PriceImpact::class);
        $this->assertSame([$stale->id], $impact->staleItems($boq)->pluck('boq_items.id')->all());
        $this->assertSame(['count' => 1, 'up' => 1, 'down' => 0, 'impact' => 200.0], $impact->summary($impact->staleItems($boq)));

        Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->assertSee('Update to current prices')
            ->set('itemStatus', 'price-changed')
            ->call('openPriceRefresh')
            ->call('refreshLinkedPrices')
            ->assertHasNoErrors();

        $this->assertSame('120.00', $stale->fresh()->ai_suggested_rate);
        $this->assertSame('pending', $stale->fresh()->status);
        $this->assertSame('120.00', $current->fresh()->ai_suggested_rate);
        $this->assertSame('100.00', $approved->fresh()->ai_suggested_rate, 'approved rates are never changed');
        $this->assertSame(0, $impact->staleItems($boq)->count());
    }

    public function test_updating_prices_needs_edit_permission(): void
    {
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view']);
        $price = HardwarePrice::factory()->create(['price' => 120]);
        $item = $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 100]);

        Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])
            ->call('refreshLinkedPrices')
            ->assertForbidden();

        $this->assertSame('100.00', $item->fresh()->ai_suggested_rate);
    }

    /* ---------------------------------------------------------------
     | Today list by role
     * --------------------------------------------------------------- */

    public function test_today_lists_price_changes_and_approvals_and_orders_by_role(): void
    {
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view', 'boq.approve']);
        $price = HardwarePrice::factory()->create(['price' => 90]);
        $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 100]);
        $this->item($boq, ['ai_suggested_rate' => 50, 'reviewed_rate' => 50, 'status' => 'reviewed']);
        $this->item($boq, ['ai_suggested_rate' => 50, 'reviewed_rate' => 50, 'status' => 'reviewed']);
        $this->actingAs($user);

        $entries = app(TodayQueue::class)->for($user)->keyBy('key');
        $this->assertSame(1, $entries['price-impact']['count']);
        $this->assertStringContainsString('status=price-changed', $entries['price-impact']['records'][0]['url']);
        $this->assertSame(2, $entries['awaiting-approval']['count']);

        // An owner sees approvals and price changes first; a quantity surveyor sees
        // review and price work first, approvals (not their focus) after.
        $this->assertSame(['awaiting-approval', 'price-impact'], app(TodayQueue::class)->for($user)->pluck('key')->take(2)->all());
        $this->assertTrue(app(TodayQueue::class)->for($user)->first()['focus']);

        $user->roles()->attach(Role::factory()->create(['slug' => 'quantity-surveyor']));
        $keys = app(TodayQueue::class)->for($user->fresh())->pluck('key')->all();
        $this->assertSame(['pending', 'price-impact', 'unmatched'], array_slice($keys, 0, 3));
        $this->assertGreaterThan(2, array_search('awaiting-approval', $keys, true));
    }

    /* ---------------------------------------------------------------
     | Morning brief
     * --------------------------------------------------------------- */

    public function test_price_change_totals_do_not_mix_row_columns_with_aggregates(): void
    {
        // MySQL (ONLY_FULL_GROUP_BY) refuses `boq_items.*` next to COUNT()/SUM(); sqlite
        // allows it, so check the SQL itself.
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view']);
        $price = HardwarePrice::factory()->create(['price' => 90]);
        $this->item($boq, ['hardware_price_id' => $price->id, 'ai_suggested_rate' => 100]);
        $this->actingAs($user);

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        app(PriceImpact::class)->summary(app(PriceImpact::class)->staleItems($boq));
        $this->assertSame(1, app(TodayQueue::class)->for($user)->keyBy('key')['price-impact']['count']);

        $aggregates = array_filter($queries, fn (string $sql) => preg_match('/\b(COUNT|SUM)\(/i', $sql)
            && str_contains($sql, 'hardware_prices'));
        $this->assertNotEmpty($aggregates);
        foreach ($aggregates as $sql) {
            $this->assertStringNotContainsString('"boq_items".*', $sql, $sql);
        }
    }

    public function test_morning_brief_is_emailed_once_a_day_and_only_with_something_to_do(): void
    {
        Notification::fake();
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view']);
        [$idle] = $this->teamBoq();
        $this->grant($idle, ['boq.view']);
        $this->item($boq, ['ai_suggested_rate' => 80]);

        $this->artisan('notifications:morning', ['--now' => true])->assertSuccessful();
        $this->artisan('notifications:morning', ['--now' => true])->assertSuccessful();

        Notification::assertSentToTimes($user, MorningBrief::class, 1);
        Notification::assertSentTo($user, MorningBrief::class, fn (MorningBrief $brief) => str_contains($brief->summary, '1 item needs review')
            && $brief->entries[0]['url'] !== '');
        Notification::assertNotSentTo($idle, MorningBrief::class);
    }

    public function test_morning_brief_respects_the_users_choice_and_local_time(): void
    {
        Notification::fake();
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view']);
        $this->item($boq, ['ai_suggested_rate' => 80]);

        // Without --now it goes only when it is the brief hour where the user is.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-21 04:00:00', 'UTC')); // a Monday
        $user->forceFill(['timezone' => 'Africa/Kampala'])->save(); // 07:00 in Kampala
        $this->artisan('notifications:morning')->assertSuccessful();
        Notification::assertSentToTimes($user, MorningBrief::class, 1);

        NotificationDelivery::query()->delete();
        $user->forceFill(['notification_preferences' => array_merge($user->notificationPreferences(), ['email_morning_brief' => false])])->save();
        $this->artisan('notifications:morning', ['--now' => true])->assertSuccessful();
        Notification::assertSentToTimes($user, MorningBrief::class, 1);
    }

    public function test_morning_brief_can_go_by_sms(): void
    {
        Notification::fake();
        Http::fake(['api.africastalking.com/*' => Http::response(['SMSMessageData' => ['Recipients' => [['status' => 'Success']]]])]);
        config([
            'messaging.sms_driver' => 'africastalking',
            'messaging.africastalking.username' => 'boq',
            'messaging.africastalking.api_key' => 'secret',
        ]);
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['boq.view']);
        $this->item($boq, ['ai_suggested_rate' => 80]);
        $user->forceFill([
            'phone' => '0772 123456',
            'notification_preferences' => array_merge($user->notificationPreferences(), ['email_morning_brief' => false, 'sms_morning_brief' => true]),
        ])->save();

        $this->artisan('notifications:morning', ['--now' => true])->assertSuccessful();

        Http::assertSent(fn ($request) => $request['to'] === '+256772123456'
            && str_contains($request['message'], '1 item needs review')
            && str_contains($request['message'], route('dashboard')));
        Notification::assertNothingSent();
    }

    /* ---------------------------------------------------------------
     | Client activity
     * --------------------------------------------------------------- */

    public function test_owner_is_told_once_when_the_client_opens_the_signing_link(): void
    {
        [$user, $boq] = $this->teamBoq();
        $boq->update(['owner_id' => $user->id]);
        $service = app(\App\Services\BoqSignatureService::class);
        $link = $service->createRequest($boq, $user);

        $this->get($link->url)->assertOk();
        $this->get($link->url)->assertOk();

        $this->assertSame(1, UserNotification::where('user_id', $user->id)->where('type', 'boq_client_opened')->count());
    }

    /* ---------------------------------------------------------------
     | Search, recent items, quick add
     * --------------------------------------------------------------- */

    public function test_search_finds_only_what_the_user_can_open(): void
    {
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['projects.view', 'boq.view']);
        $boq->project->update(['name' => 'Kololo Apartments']);
        [$other, $otherBoq] = $this->teamBoq();
        $otherBoq->project->update(['name' => 'Kololo Mall']);

        Livewire::actingAs($user)->test(GlobalSearch::class)
            ->set('query', 'Kololo')
            ->assertSee('Kololo Apartments')
            ->assertDontSee('Kololo Mall')
            ->set('query', 'expense')
            ->assertSee('Record an expense');
    }

    public function test_recently_opened_items_are_listed_when_nothing_is_typed(): void
    {
        [$user, $boq] = $this->teamBoq();
        $this->grant($user, ['projects.view', 'boq.view']);
        $boq->update(['name' => 'Ground floor BOQ']);

        Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq->fresh()]);

        $this->assertSame($boq->project_id, RecentItems::lastProjectId($user));
        Livewire::actingAs($user)->test(GlobalSearch::class)
            ->assertSee('Recently opened')
            ->assertSee('Ground floor BOQ');
    }

    public function test_quick_add_opens_the_expense_form_on_the_last_project(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $project = Project::createForUser($user, ['name' => 'Site A', 'code' => 'SA-1', 'currency' => 'UGX', 'status' => 'active']);
        RecentItems::record($user, 'project', $project->id, 'Site A');

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Quick add')->assertSee('Record an expense');

        Livewire::withQueryParams(['new' => 1])->actingAs($user)->test(ExpensesIndex::class)
            ->assertSet('showForm', true)
            ->assertSet('project_id', $project->id);
    }

    /* ---------------------------------------------------------------
     | Shorter menu
     * --------------------------------------------------------------- */

    public function test_menu_follows_role_defaults_until_the_user_chooses(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $user->roles()->attach(Role::factory()->create(['slug' => 'site-engineer']));
        $this->grant($user, ['hardware-prices.view']);

        $this->assertContains('price-changes', Navigation::hiddenFor($user));
        $this->actingAs($user)->get(route('preferences'))->assertOk()
            ->assertDontSee('<span class="boq-nav-label">Price Changes</span>', false)
            ->assertSee('<span class="boq-nav-label">Get Prices</span>', false);

        Livewire::actingAs($user)->test(Preferences::class)
            ->set('menuItems', ['projects', 'boqs', 'price-changes'])
            ->call('saveMenu');

        $user->refresh();
        $this->assertTrue(Navigation::customised($user));
        $this->assertNotContains('price-changes', Navigation::hiddenFor($user));
        $this->assertContains('prices', Navigation::hiddenFor($user));
        // A hidden page still opens, and shows in the menu while it is open.
        $this->actingAs($user)->get(route('preferences'))->assertOk()
            ->assertSee('<span class="boq-nav-label">Price Changes</span>', false)
            ->assertDontSee('<span class="boq-nav-label">Get Prices</span>', false);
        $this->actingAs($user)->get(route('hardware-prices.index'))->assertOk()
            ->assertSee('<span class="boq-nav-label">Get Prices</span>', false);
    }

    /* ---------------------------------------------------------------
     | Prices from a quotation photo
     * --------------------------------------------------------------- */

    public function test_prices_are_read_from_a_quotation_photo_previewed_then_imported(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $this->grant($user, ['hardware-prices.view', 'hardware-prices.manage']);

        $this->mock(ReceiptExtractionService::class)->shouldReceive('extract')->once()->andReturn([
            'supplier' => 'Roofings Ltd', 'purchase_date' => '2026-12-18', 'description' => 'Cement', 'quantity' => 1, 'unit' => 'bag',
            'rate' => 32000, 'total' => 1500000, 'currency' => 'UGX', 'payment_method' => null,
            'warnings' => ['Line 3 is hard to read.'],
            'items' => [
                ['description' => 'Portland cement 50kg', 'quantity' => 10, 'unit' => 'bag', 'rate' => 32000, 'total' => 320000],
                ['description' => 'Y12 bar', 'quantity' => 20, 'unit' => 'length', 'rate' => 45000, 'total' => 900000],
                ['description' => 'Unreadable', 'quantity' => 1, 'unit' => 'item', 'rate' => null, 'total' => null],
            ],
            'provider' => 'gemini',
        ]);

        $component = Livewire::withQueryParams(['quote' => 1])->actingAs($user)->test(PricesIndex::class)
            ->assertSet('showImport', true)
            ->assertSet('importMode', 'quote')
            ->set('quoteFile', UploadedFile::fake()->image('quote.jpg'))
            ->set('quoteCategory', 'Building materials')
            ->set('quoteLocation', 'Kampala')
            ->call('previewQuote')
            ->assertHasNoErrors()
            ->assertSee('Line 3 is hard to read.');

        $this->assertSame(2, $component->get('importPreview')['created']);
        $this->assertSame(0, HardwarePrice::count(), 'nothing is saved before confirming');

        $component->call('importCsv')->assertHasNoErrors();

        $prices = HardwarePrice::orderBy('price')->get();
        $this->assertSame(['Portland cement 50kg', 'Y12 bar'], $prices->pluck('item_name')->all());
        $this->assertSame('Roofings Ltd', $prices[0]->supplier);
        $this->assertSame($organisation->id, $prices[0]->organisation_id);
        $this->assertSame('Kampala', $prices[0]->location);
    }

    /* ---------------------------------------------------------------
     | Speed
     * --------------------------------------------------------------- */

    public function test_dashboard_stays_light_with_many_projects(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $this->grant($user, ['projects.view', 'boq.view', 'boq.approve', 'reports.view', 'hardware-prices.view']);
        for ($i = 0; $i < 25; $i++) {
            $project = Project::factory()->assignedTo($user)->create(['organisation_id' => $organisation->id, 'user_id' => $user->id, 'status' => 'active']);
            $boq = Boq::factory()->create(['organisation_id' => $organisation->id, 'project_id' => $project->id, 'status' => 'approved']);
            BoqItem::factory()->count(3)->create(['boq_id' => $boq->id, 'status' => 'approved', 'approved_rate' => 10, 'quantity' => 1, 'currency' => 'UGX']);
        }
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->get(route('dashboard'))->assertOk();

        // The budget check is cached between loads; the page must not grow with every project.
        $this->assertLessThan(180, count(\Illuminate\Support\Facades\DB::getQueryLog()));
    }

    /* ---------------------------------------------------------------
     | Helpers
     * --------------------------------------------------------------- */

    /** A member of a new organisation, assigned to a project with a BOQ under review. */
    private function teamBoq(): array
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $organisation->id]);
        $project = Project::factory()->assignedTo($user)->create(['organisation_id' => $organisation->id, 'user_id' => $user->id, 'status' => 'active']);
        $boq = Boq::factory()->create(['organisation_id' => $organisation->id, 'project_id' => $project->id, 'status' => 'under_review', 'currency' => 'UGX']);

        return [$user, $boq];
    }

    private function item(Boq $boq, array $attributes = []): BoqItem
    {
        return BoqItem::factory()->create(array_merge([
            'boq_id' => $boq->id, 'quantity' => 1, 'original_rate' => 50, 'ai_suggested_rate' => null,
            'reviewed_rate' => null, 'approved_rate' => null, 'status' => 'pending', 'currency' => 'UGX',
        ], $attributes));
    }

    /** @param list<string> $slugs */
    private function grant(User $user, array $slugs): void
    {
        foreach ($slugs as $slug) {
            $user->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]]));
        }
    }
}
