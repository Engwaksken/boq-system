<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Show as BoqShow;
use App\Livewire\Dashboard;
use App\Livewire\Projects\Index as ProjectsIndex;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\HardwarePrice;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\PriceMatchingService;
use App\Services\TodayQueue;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TodayQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['boqs.deadline_warning_days' => 7]);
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

    private function entry(User $user, string $key): ?array
    {
        return app(TodayQueue::class)->for($user)->firstWhere('key', $key);
    }

    public function test_empty_workspace_has_an_empty_queue_and_dashboard_says_so(): void
    {
        $user = $this->user(Organisation::factory()->create());

        $this->assertTrue(app(TodayQueue::class)->for($user)->isEmpty());

        Livewire::actingAs($user)->test(Dashboard::class)
            ->assertSee(__('You are up to date.'))
            ->assertSet('refreshedAt', fn ($value) => $value !== null);
    }

    public function test_deadlines_use_the_configured_window_and_skip_closed_projects(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user, ['expected_completion_date' => now()->subDay()->toDateString()]);
        $this->project($user, ['expected_completion_date' => now()->toDateString()]);
        $this->project($user, ['expected_completion_date' => now()->addDays(7)->toDateString()]);
        $this->project($user, ['expected_completion_date' => now()->addDays(8)->toDateString()]);
        $this->project($user, ['status' => 'completed', 'expected_completion_date' => now()->subDays(3)->toDateString()]);
        $this->project($user, ['expected_completion_date' => null]);

        $this->assertSame(1, $this->entry($user, 'overdue')['count']);
        $this->assertSame(\App\Services\TodayQueue::BLOCKING, $this->entry($user, 'overdue')['severity']);
        $this->assertSame(2, $this->entry($user, 'due-soon')['count']);
        $this->assertSame(1, $this->entry($user, 'no-date')['count']);

        // Blocking issues come first.
        $this->assertSame('overdue', app(TodayQueue::class)->for($user)->first()['key']);
    }

    public function test_project_counts_reconcile_with_the_filtered_project_list(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user, ['expected_completion_date' => now()->subDays(2)->toDateString()]);
        $this->project($user, ['expected_completion_date' => now()->addDays(3)->toDateString()]);
        $this->project($user, ['status' => 'draft']);
        $this->project($user, ['expected_completion_date' => null]);

        foreach (['overdue', 'due-soon', 'draft-no-boq', 'no-date'] as $filter) {
            $listed = Livewire::actingAs($user)->withQueryParams(['filter' => $filter])
                ->test(ProjectsIndex::class)->viewData('projects')->total();

            $this->assertSame($this->entry($user, $filter)['count'], $listed, "filter {$filter}");
        }
    }

    public function test_unknown_project_filter_falls_back_to_all(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user);

        Livewire::actingAs($user)->withQueryParams(['filter' => 'bogus'])
            ->test(ProjectsIndex::class)->assertSet('filter', '');
    }

    public function test_boq_items_separate_unmatched_from_unpriced_and_drop_out_when_approved(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $project = $this->project($user);
        $boq = Boq::factory()->create(['organisation_id' => $user->organisation_id, 'project_id' => $project->id]);
        $price = HardwarePrice::factory()->create();

        // Matched, priced, awaiting review.
        BoqItem::factory()->create(['boq_id' => $boq->id, 'hardware_price_id' => $price->id, 'ai_suggested_rate' => 500, 'status' => 'pending']);
        // Matched to a price but no suggested rate yet.
        BoqItem::factory()->create(['boq_id' => $boq->id, 'hardware_price_id' => $price->id, 'ai_suggested_rate' => null, 'status' => 'reviewed']);
        // Unmatched and unpriced.
        BoqItem::factory()->create(['boq_id' => $boq->id, 'hardware_price_id' => null, 'ai_suggested_rate' => 0, 'status' => 'reviewed']);
        // Approved with a manual rate: settled, not in the queue.
        BoqItem::factory()->create(['boq_id' => $boq->id, 'hardware_price_id' => null, 'ai_suggested_rate' => null, 'status' => 'approved']);

        $this->assertSame(1, $this->entry($user, 'pending')['count']);
        $this->assertSame(1, $this->entry($user, 'unmatched')['count']);
        $this->assertSame(2, $this->entry($user, 'unpriced')['count']);

        // The link opens the BOQ with that filter, and the filtered list has the same count.
        $this->assertStringContainsString('status=unmatched', $this->entry($user, 'unmatched')['url']);
        foreach (['pending', 'unmatched', 'unpriced'] as $state) {
            $listed = Livewire::actingAs($user)->withQueryParams(['status' => $state])
                ->test(BoqShow::class, ['boq' => $boq])
                ->assertSet('itemStatus', $state)
                ->viewData('items')->total();

            $this->assertSame($this->entry($user, $state)['count'], $listed, "state {$state}");
        }

        BoqItem::where('boq_id', $boq->id)->update(['status' => 'approved']);
        $this->assertNull($this->entry($user, 'pending'));
        $this->assertNull($this->entry($user, 'unmatched'));
        $this->assertNull($this->entry($user, 'unpriced'));
    }

    public function test_members_only_see_issues_on_their_assigned_projects(): void
    {
        $org = Organisation::factory()->create();
        $admin = $this->user($org);
        $member = $this->user($org, 'user');

        $this->project($admin, ['expected_completion_date' => now()->subDay()->toDateString()]);
        $hidden = $this->project($admin);
        BoqItem::factory()->create(['boq_id' => Boq::factory()->create(['organisation_id' => $org->id, 'project_id' => $hidden->id])->id]);

        $other = $this->user(Organisation::factory()->create());
        $this->project($other, ['expected_completion_date' => now()->subDay()->toDateString()]);

        $this->assertSame(1, $this->entry($admin, 'overdue')['count']);
        $this->assertSame(1, $this->entry($admin, 'pending')['count']);
        $this->assertNull($this->entry($member, 'overdue'));
        $this->assertNull($this->entry($member, 'pending'));
    }

    public function test_summary_sentence_is_built_from_real_counts(): void
    {
        $user = $this->user(Organisation::factory()->create());
        $this->project($user, ['expected_completion_date' => now()->addDays(2)->toDateString()]);
        $boq = Boq::factory()->create(['organisation_id' => $user->organisation_id, 'project_id' => $this->project($user)->id]);
        BoqItem::factory()->count(3)->create(['boq_id' => $boq->id]);

        $queue = app(TodayQueue::class);
        $this->assertSame(
            '3 items need review; 1 project deadline is approaching.',
            $queue->summary($queue->for($user)),
        );
    }

    public function test_price_summary_reports_no_baseline_instead_of_zero_change(): void
    {
        $price = HardwarePrice::factory()->create(['price' => 1000]);
        $method = new \ReflectionMethod(PriceMatchingService::class, 'getPriceHistorySummary');

        $summary = $method->invoke(app(PriceMatchingService::class), $price);

        $this->assertNull($summary['change']);
        $this->assertNull($summary['change_percent']);
    }
}
