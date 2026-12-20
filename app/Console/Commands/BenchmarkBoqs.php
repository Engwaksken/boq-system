<?php

namespace App\Console\Commands;

use App\Models\Boq;
use App\Models\User;
use App\Services\BoqTotals;
use App\Services\TodayQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Measures the main dashboard and BOQ queries on this server for a real user,
 * repeating each several times and printing median and p95 times (roadmap 06:
 * p95 within 2 seconds). Read-only: nothing is created or changed.
 */
class BenchmarkBoqs extends Command
{
    protected $signature = 'boqs:benchmark {user : User id or email to measure as} {--runs=20 : Repetitions per measurement}';

    protected $description = 'Time the Today queue, BOQ totals and the largest BOQ for one user (read-only)';

    public function handle(TodayQueue $queue, BoqTotals $totals): int
    {
        $identifier = (string) $this->argument('user');
        $user = User::query()->where('email', $identifier)->orWhere('id', is_numeric($identifier) ? (int) $identifier : 0)->first();
        if (! $user) {
            $this->error('User not found.');

            return self::FAILURE;
        }
        auth()->setUser($user);
        $runs = max(3, min(200, (int) $this->option('runs')));

        $largest = Boq::visibleTo($user)->withCount('items')->orderByDesc('items_count')->first();
        $this->info('Measuring as '.$user->email.($largest ? " · largest BOQ #{$largest->id} ({$largest->items_count} lines)" : ' · no BOQs'));

        $measurements = [
            'Today queue' => fn () => $queue->for($user),
        ];
        if ($largest) {
            $measurements['BOQ totals (largest BOQ)'] = fn () => $totals->forBoq($largest);
            $measurements['BOQ item stats (largest BOQ)'] = fn () => DB::table('boq_items')->where('boq_id', $largest->id)
                ->selectRaw('COUNT(*) total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) pending', ['pending'])->first();
            $measurements['BOQ items page 1 (largest BOQ)'] = fn () => $largest->items()->orderBy('id')->paginate(25);
        }

        $rows = [];
        foreach ($measurements as $label => $work) {
            $times = [];
            for ($i = 0; $i < $runs; $i++) {
                $start = hrtime(true);
                $work();
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            sort($times);
            $p95 = $times[(int) ceil(0.95 * count($times)) - 1];
            $rows[] = [$label, number_format($times[intdiv(count($times), 2)], 1), number_format($p95, 1), $p95 <= 2000 ? 'yes' : 'NO'];
        }

        $this->table(['Measurement', 'Median ms', 'p95 ms', 'Within 2 s'], $rows);

        return self::SUCCESS;
    }
}
