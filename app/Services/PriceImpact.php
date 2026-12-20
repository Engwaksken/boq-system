<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BOQ items still priced at an old supplier price: the item is linked to a
 * hardware price, is not approved, and its suggested rate no longer equals that
 * price's current value (same currency only; approved rates are never touched).
 *
 * Used by the dashboard's Today list ("Prices changed on your BOQs"), the BOQ
 * page's "Price changed" filter and its "Update to current prices" action.
 */
class PriceImpact
{
    /** Stale items in one BOQ, or across every BOQ the user can see. */
    public function staleItems(Boq|User $scope): Builder
    {
        $query = BoqItem::query()
            ->select('boq_items.*')
            ->join('hardware_prices', 'hardware_prices.id', '=', 'boq_items.hardware_price_id')
            ->where('hardware_prices.is_active', true)
            ->whereRaw('LOWER(hardware_prices.currency) = LOWER(boq_items.currency)')
            ->whereNotNull('boq_items.ai_suggested_rate')
            ->whereRaw('ABS(hardware_prices.price - boq_items.ai_suggested_rate) >= 0.005')
            ->where(fn ($q) => $q->whereNull('boq_items.status')->orWhere('boq_items.status', '!=', 'approved'));

        return $scope instanceof Boq
            ? $query->where('boq_items.boq_id', $scope->id)
            : $query->whereIn('boq_items.boq_id', Boq::visibleTo($scope)->select('boqs.id'));
    }

    /**
     * Count, items whose price went up / down, and the change to the BOQ total
     * if every stale item moved to the current price.
     *
     * @return array{count: int, up: int, down: int, impact: float}
     */
    public function summary(Builder $stale): array
    {
        // select() replaces the query's `boq_items.*`: MySQL refuses row columns
        // mixed with aggregates when there is no GROUP BY.
        $row = (clone $stale)->reorder()->toBase()
            ->select(DB::raw('COUNT(*) as items'))
            ->selectRaw('SUM(CASE WHEN hardware_prices.price > boq_items.ai_suggested_rate THEN 1 ELSE 0 END) as up')
            ->selectRaw('SUM((hardware_prices.price - boq_items.ai_suggested_rate) * COALESCE(boq_items.quantity, 0)) as impact')
            ->first();

        $count = (int) ($row->items ?? 0);
        $up = (int) ($row->up ?? 0);

        return ['count' => $count, 'up' => $up, 'down' => $count - $up, 'impact' => round((float) ($row->impact ?? 0), 2)];
    }

    /**
     * Move every stale item in the BOQ to its linked price's current value. Each
     * item goes back to "pending" for review, as with any new suggested price.
     *
     * @return int  items updated
     */
    public function refresh(Boq $boq, int $userId, PriceMatchingService $matcher): int
    {
        return DB::transaction(function () use ($boq, $userId, $matcher): int {
            $items = $this->staleItems($boq)->lockForUpdate()->with(['hardwarePrice', 'boq.project'])->get();

            foreach ($items as $item) {
                $matcher->applyManualPrice($item, $item->hardwarePrice, $userId);
            }

            if ($items->isNotEmpty()) {
                \App\Support\Activity::record('boq.prices_refreshed', $boq, \App\Support\Activity::boqRef($boq->id),
                    null, ['items' => $items->count()]);
            }

            return $items->count();
        });
    }
}
