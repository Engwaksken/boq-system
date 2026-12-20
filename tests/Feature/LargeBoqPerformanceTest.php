<?php

namespace Tests\Feature;

use App\Livewire\Boqs\Show as BoqShow;
use App\Models\Boq;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\BoqTotals;
use App\Services\TodayQueue;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Roadmap 06: test with representative large BOQs (10,000 lines). Limits are
 * generous so the test is stable on slow machines; use `php artisan
 * boqs:benchmark` on staging hardware for real p95 figures.
 *
 * @group performance
 */
class LargeBoqPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private const LINES = 10000;

    public function test_a_10000_line_boq_stays_responsive(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['organisation_id' => $org->id]);
        $user->roles()->attach(Role::where('slug', 'administrator')->value('id'), ['organisation_id' => $org->id]);
        $project = Project::factory()->create(['organisation_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
        $boq = Boq::factory()->create(['organisation_id' => $org->id, 'project_id' => $project->id, 'currency' => 'UGX']);

        $now = now()->toDateTimeString();
        foreach (array_chunk(range(1, self::LINES), 500) as $chunk) {
            DB::table('boq_items')->insert(array_map(fn ($i) => [
                'boq_id' => $boq->id, 'item_code' => 'L'.$i, 'description' => 'Line '.$i, 'original_language' => 'en',
                'unit' => 'm3', 'quantity' => 10, 'original_rate' => 1000, 'ai_suggested_rate' => $i % 3 ? 1100 : null,
                'amount' => 10000, 'currency' => 'UGX', 'status' => $i % 5 ? 'pending' : 'approved',
                'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        $time = function (callable $work): float {
            $start = microtime(true);
            $work();

            return microtime(true) - $start;
        };

        $queue = $time(fn () => app(TodayQueue::class)->for($user));
        $totals = $time(fn () => app(BoqTotals::class)->forBoq($boq));
        $page = $time(fn () => Livewire::actingAs($user)->test(BoqShow::class, ['boq' => $boq])->assertOk());

        $this->assertLessThan(10, $queue, "Today queue took {$queue}s");
        $this->assertLessThan(5, $totals, "BOQ totals took {$totals}s");
        $this->assertLessThan(15, $page, "BOQ page took {$page}s");

        $entry = app(TodayQueue::class)->for($user)->firstWhere('key', 'pending');
        $this->assertSame(8000, $entry['count']);
    }
}
