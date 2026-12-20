<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\FollowUp;
use App\Models\HardwarePrice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Adoption measures from the roadmap (07), worked out from activity the
 * platform already records — never from BOQ contents. Each measure is given
 * for the chosen period and the period before it, so the trend is visible.
 */
class AdoptionMetrics
{
    /** Actions that count as meaningful work (not page views). */
    private const MEANINGFUL = [
        'boq_item.reviewed', 'boq_item.approved', 'boq_item.rejected', 'boq_item.clarification_requested',
        'boq.estimates_imported', 'boq.revision_created', 'follow_up.created', 'follow_up.completed',
        'comment.posted', 'import.completed', 'bulk.completed',
    ];

    /**
     * @return list<array{key: string, label: string, definition: string, value: ?string, previous: ?string, better: ?bool, goal: string}>
     */
    public function forOrganisation(?int $organisationId, int $days): array
    {
        $end = now();
        $start = now()->subDays($days);
        $prevStart = now()->subDays($days * 2);

        $current = $this->compute($organisationId, $start, $end);
        $previous = $this->compute($organisationId, $prevStart, $start);

        $row = function (string $key, string $label, string $definition, string $goal, bool $higherIsBetter, callable $format) use ($current, $previous) {
            $value = $current[$key];
            $before = $previous[$key];

            return [
                'key' => $key,
                'label' => $label,
                'definition' => $definition,
                'value' => $value === null ? null : $format($value),
                'previous' => $before === null ? null : $format($before),
                'better' => $value === null || $before === null || $value == $before ? null : (($value > $before) === $higherIsBetter),
                'goal' => $goal,
            ];
        };
        $percent = fn ($v) => round($v).'%';
        $hours = fn ($v) => $v >= 48 ? round($v / 24, 1).' '.__('days') : round($v, 1).' '.__('hours');
        $seconds = fn ($v) => round($v, 1).' s';
        $count = fn ($v) => (string) $v;

        return [
            $row('repeat_use', __('Active team repeat use'), __('Share of active projects whose team did meaningful work on 2 or more days a week.'), __('Improve from baseline'), true, $percent),
            $row('resolution_hours', __('Resolution time'), __('Median time from a follow-up being raised to being completed.'), __('25% reduction'), false, $hours),
            $row('review_completion', __('BOQ review completion'), __('Share of BOQs with review activity in the period that are now fully approved.'), __('+15 percentage points'), true, $percent),
            $row('price_follow_up', __('Price follow-up'), __('Share of BOQ items linked to a changed price that were reviewed, approved, rejected or queried after the change.'), __('Track the trend'), true, $percent),
            $row('bulk_seconds', __('Bulk efficiency'), __('Median time to complete an import or bulk edit.'), __('50% reduction'), false, $seconds),
            $row('import_failures', __('Import failures'), __('Imports that could not be read or saved.'), __('Down'), false, $count),
            $row('clarifications', __('Rate clarifications'), __('Questions raised about suggested rates (a sign of trust in prices).'), __('Track the trend'), false, $count),
        ];
    }

    /** @return array<string, float|int|null> */
    private function compute(?int $organisationId, CarbonInterface $from, CarbonInterface $to): array
    {
        $logs = AuditLog::query()
            ->when($organisationId === null, fn ($q) => $q->whereNull('organisation_id'), fn ($q) => $q->where('organisation_id', $organisationId))
            ->whereBetween('created_at', [$from, $to]);

        // 1. Repeat use: per project and week, distinct days with meaningful actions.
        $projectOf = $this->projectResolver($organisationId);
        $daysByProjectWeek = [];
        (clone $logs)->whereIn('action', self::MEANINGFUL)->whereNotNull('reference')
            ->get(['reference', 'created_at'])
            ->each(function (AuditLog $log) use (&$daysByProjectWeek, $projectOf) {
                $project = $projectOf($log->reference);
                if ($project !== null) {
                    $daysByProjectWeek[$project.'|'.$log->created_at->format('o-W')][$log->created_at->toDateString()] = true;
                }
            });
        $projectWeeks = count($daysByProjectWeek);
        $repeat = $projectWeeks === 0 ? null : count(array_filter($daysByProjectWeek, fn ($days) => count($days) >= 2)) / $projectWeeks * 100;

        // 2. Resolution time: follow-ups completed in the period.
        $resolution = FollowUp::query()
            ->when($organisationId === null, fn ($q) => $q->whereNull('organisation_id'), fn ($q) => $q->where('organisation_id', $organisationId))
            ->where('status', FollowUp::DONE)->whereBetween('completed_at', [$from, $to])
            ->get(['created_at', 'completed_at'])
            ->map(fn (FollowUp $f) => $f->created_at->diffInMinutes($f->completed_at) / 60);

        // 3. Review completion: BOQs with review decisions in the period, now fully approved.
        $reviewedBoqIds = (clone $logs)->whereIn('action', ['boq_item.reviewed', 'boq_item.approved', 'boq_item.rejected'])
            ->where('reference', 'like', 'boq:%')->pluck('reference')->unique()
            ->map(fn ($ref) => (int) substr($ref, 4))->values();
        $approvedBoqs = $reviewedBoqIds->isEmpty() ? 0 : Boq::whereIn('id', $reviewedBoqIds)->where('status', 'approved')->count();
        $reviewCompletion = $reviewedBoqIds->isEmpty() ? null : $approvedBoqs / $reviewedBoqIds->count() * 100;

        // 4. Price follow-up: items linked to prices that changed in the period.
        $changedPrices = HardwarePrice::query()->visibleTo($organisationId)->whereBetween('price_changed_at', [$from, $to])
            ->pluck('price_changed_at', 'id');
        $priceFollowUp = null;
        if ($changedPrices->isNotEmpty()) {
            $linked = BoqItem::query()->whereIn('hardware_price_id', $changedPrices->keys())
                ->whereHas('boq', fn ($q) => $organisationId === null ? $q->whereNull('organisation_id') : $q->where('organisation_id', $organisationId))
                ->get(['id', 'hardware_price_id', 'reviewed_at', 'approved_at', 'rejected_at']);
            if ($linked->isNotEmpty()) {
                $queried = (clone $logs)->where('action', 'boq_item.clarification_requested')->pluck('entity_id')->flip();
                $actedOn = $linked->filter(function (BoqItem $item) use ($changedPrices, $queried) {
                    $changedAt = $changedPrices[$item->hardware_price_id];
                    foreach (['reviewed_at', 'approved_at', 'rejected_at'] as $field) {
                        if ($item->{$field} && $item->{$field}->gte($changedAt)) {
                            return true;
                        }
                    }

                    return $queried->has($item->id);
                });
                $priceFollowUp = $actedOn->count() / $linked->count() * 100;
            }
        }

        // 5. Bulk efficiency: durations recorded on imports and bulk edits.
        $durations = (clone $logs)->whereIn('action', ['import.completed', 'bulk.completed', 'boq.estimates_imported'])
            ->get(['new_value'])
            ->map(fn (AuditLog $log) => $log->new_value['duration_ms'] ?? null)
            ->filter(fn ($ms) => is_numeric($ms))
            ->map(fn ($ms) => $ms / 1000);

        return [
            'repeat_use' => $repeat,
            'resolution_hours' => self::median($resolution),
            'review_completion' => $reviewCompletion,
            'price_follow_up' => $priceFollowUp,
            'bulk_seconds' => self::median($durations),
            'import_failures' => (clone $logs)->where('action', 'import.failed')->count(),
            'clarifications' => (clone $logs)->where('action', 'boq_item.clarification_requested')->count(),
        ];
    }

    /** Maps an activity reference ("boq:12" / "project:3") to its project id. */
    private function projectResolver(?int $organisationId): callable
    {
        $boqProjects = [];

        return function (string $reference) use (&$boqProjects): ?int {
            if (str_starts_with($reference, 'project:')) {
                return (int) substr($reference, 8);
            }
            if (str_starts_with($reference, 'boq:')) {
                $boqId = (int) substr($reference, 4);
                $boqProjects[$boqId] ??= Boq::withTrashed()->whereKey($boqId)->value('project_id');

                return $boqProjects[$boqId];
            }

            return null;
        };
    }

    private static function median(Collection $values): ?float
    {
        $sorted = $values->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return null;
        }

        return $n % 2 ? (float) $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2;
    }
}
