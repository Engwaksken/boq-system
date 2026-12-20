<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BoqItem;
use App\Models\HardwarePrice;
use App\Models\PriceHistory;
use App\Services\HardwarePriceFetchingService;
use App\Services\PriceMatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HardwarePriceController extends Controller
{
    public function __construct(
        private HardwarePriceFetchingService $fetchingService,
        private PriceMatchingService $matchingService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = HardwarePrice::active()
            ->visibleTo($request->user()->organisation_id)
            ->with('organisation');

        if ($request->filled('category')) {
            $query->byCategory($request->category);
        }

        if ($request->filled('supplier')) {
            $query->bySupplier($request->supplier);
        }

        // location: an exact location or region name; location_search: part of either.
        if ($request->filled('location')) {
            $query->byLocation($request->location);
        }

        if ($request->filled('region')) {
            $query->inRegion((string) $request->input('region'));
        }

        if ($request->filled('location_search')) {
            $query->locationLike((string) $request->input('location_search'));
        }

        if (in_array($request->input('price_type'), [HardwarePrice::TYPE_HARDWARE, HardwarePrice::TYPE_FACTORY], true)) {
            $query->where('price_type', $request->input('price_type'));
        }

        if ($request->filled('brand')) {
            $query->where('brand', $request->input('brand'));
        }

        // source: "general" = shared market prices, "mine" = my organisation's own.
        if ($request->input('source') === 'general') {
            $query->whereNull('organisation_id');
        } elseif ($request->input('source') === 'mine' && $request->user()->organisation_id !== null) {
            $query->where('organisation_id', $request->user()->organisation_id);
        }

        if ($request->filled('search')) {
            $query->search($request->search);
        }

        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->min_price);
        }

        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->max_price);
        }

        if ($request->filled('date_from')) {
            $query->where('fetched_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('fetched_at', '<=', $request->date_to);
        }

        $sortBy = in_array($request->get('sort_by'), ['fetched_at', 'last_verified_at', 'price', 'item_name', 'supplier', 'location'], true)
            ? $request->get('sort_by')
            : 'fetched_at';
        $sortDir = strtolower((string) $request->get('sort_dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortDir);

        $perPage = min($request->get('per_page', 20), 100);
        $prices = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $prices,
        ]);
    }

    public function show(Request $request, HardwarePrice $hardwarePrice): JsonResponse
    {
        abort_unless($hardwarePrice->isVisibleTo($request->user()->organisation_id), 403);

        $hardwarePrice->load(['priceHistories' => fn ($q) => $q->orderBy('recorded_at', 'desc')->limit(50)]);

        return response()->json([
            'success' => true,
            'data' => $hardwarePrice,
        ]);
    }

    public function history(Request $request, HardwarePrice $hardwarePrice): JsonResponse
    {
        abort_unless($hardwarePrice->isVisibleTo($request->user()->organisation_id), 403);

        $histories = PriceHistory::where('hardware_price_id', $hardwarePrice->id)
            ->orderBy('recorded_at', 'desc')
            ->paginate($request->get('per_page', 50));

        $summary = [
            'current_price' => $hardwarePrice->price,
            'currency' => $hardwarePrice->currency,
            'lowest_price' => $hardwarePrice->lowest_price,
            'highest_price' => $hardwarePrice->highest_price,
            'average_price' => $hardwarePrice->average_price,
            'price_change' => $hardwarePrice->price_change,
            'price_change_percent' => $hardwarePrice->price_change_percent,
            'total_records' => $hardwarePrice->priceHistories()->count() + 1,
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'item' => $hardwarePrice,
                'summary' => $summary,
                'history' => $histories,
            ],
        ]);
    }

    public function compare(Request $request): JsonResponse
    {
        $ids = $request->input('ids', []);
        $ids = is_array($ids)
            ? array_values(array_unique(array_filter(array_map('intval', $ids))))
            : [];

        if (count($ids) < 2 || count($ids) > 10) {
            return response()->json([
                'success' => false,
                'message' => 'Choose 2 to 10 different prices to compare.',
            ], 422);
        }

        $items = HardwarePrice::active()
            ->visibleTo($request->user()->organisation_id)
            ->whereIn('id', $ids)
            ->get();

        if ($items->count() !== count($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'One or more of the selected prices are no longer available.',
            ], 404);
        }

        $comparison = $items->map(function (HardwarePrice $item) {
            $prices = $item->priceHistories()->orderBy('recorded_at')->pluck('price')
                ->map(fn ($price) => (float) $price)
                ->push((float) $item->price)
                ->all();
            $first = $prices[0];
            $last = $prices[count($prices) - 1];

            return [
                'id' => $item->id,
                'item_name' => $item->item_name,
                'brand' => $item->brand,
                'category' => $item->category,
                'specification' => $item->specification,
                'unit' => $item->unit,
                'price' => (float) $item->price,
                'currency' => $item->currency,
                'supplier' => $item->supplier,
                'location' => $item->location,
                'region' => $item->region,
                'source_reference' => $item->source_reference,
                'fetched_at' => $item->fetched_at?->format('Y-m-d H:i'),
                'valid_until' => $item->valid_until?->toDateString(),
                'tax_inclusive' => $item->tax_inclusive,
                'delivery_terms' => $item->delivery_terms,
                'is_stale' => $item->isStale(),
                'needs_review' => $item->review_status === \App\Models\HardwarePrice::REVIEW_PENDING,
                'price_history' => [
                    'records' => count($prices),
                    'lowest' => min($prices),
                    'highest' => max($prices),
                    'average' => round(array_sum($prices) / count($prices), 2),
                    // Null when there is no earlier price (or it was zero): "no baseline", not 0%.
                    'change' => count($prices) > 1 ? round($last - $first, 2) : null,
                    'change_percent' => count($prices) > 1 && $first > 0
                        ? round((($last - $first) / $first) * 100, 2)
                        : null,
                    'trend' => $this->calculateTrend($prices),
                ],
                'rating' => $this->calculateRating($item, $prices),
                'badges' => [],
            ];
        })->values();

        // Like-for-like only: same unit family (converted to a base unit), same
        // currency and same tax basis. Offers outside the largest comparable group
        // are shown but never ranked as cheapest. No currency is converted.
        $comparison = $comparison->map(function (array $item) {
            $basis = \App\Support\Units::basis($item['unit'], $item['specification']);
            // A unit that cannot be converted is still comparable with offers in exactly the same unit.
            if ($basis === null && trim((string) $item['unit']) !== '') {
                $unit = mb_strtolower(trim((string) $item['unit']));
                $basis = ['family' => 'unit:'.$unit, 'base' => $unit, 'factor' => 1.0, 'assumption' => null];
            }
            $tax = $item['tax_inclusive'] === null ? 'unknown' : ($item['tax_inclusive'] ? 'incl' : 'excl');
            $item['base_unit'] = $basis['base'] ?? null;
            $item['unit_price'] = $basis ? round($item['price'] / $basis['factor'], 4) : null;
            $item['conversion_assumption'] = $basis['assumption'] ?? null;
            $item['basis_key'] = $basis ? $basis['family'].'|'.strtoupper((string) $item['currency']).'|'.$tax : null;

            return $item;
        });

        $groups = $comparison->whereNotNull('basis_key')->groupBy('basis_key')->filter(fn ($group) => $group->count() >= 2);
        $rankedKey = $groups->sortByDesc(fn ($group) => $group->count())->keys()->first();
        $ranked = $rankedKey !== null ? $groups[$rankedKey] : collect();

        $cheapestUnit = $ranked->min('unit_price');
        $comparison = $comparison->map(function (array $item) use ($rankedKey, $ranked, $comparison, $cheapestUnit) {
            $item['comparable'] = $rankedKey !== null && $item['basis_key'] === $rankedKey;
            $item['comparison_note'] = match (true) {
                $item['comparable'] => null,
                $item['basis_key'] === null => 'Unit "'.($item['unit'] ?: '—').'" cannot be converted, so it is not ranked.',
                $rankedKey === null => 'No other offer has the same unit type, currency and tax basis.',
                default => self::basisDifference($item['basis_key'], $rankedKey),
            };
            $item['variance_percent'] = $item['comparable'] && $cheapestUnit > 0
                ? round((($item['unit_price'] - $cheapestUnit) / $cheapestUnit) * 100, 2)
                : null;
            unset($item['basis_key']);

            return $item;
        });

        $rankedItems = $comparison->where('comparable', true);
        $lowestPrice = $rankedItems->sortBy('unit_price')->first();
        $bestValue = $rankedItems->sortByDesc(fn ($i) => $i['rating']['value_score'] * 1000 - $i['unit_price'] / max($cheapestUnit ?: 1, 0.0001))->first();
        $bestRated = $comparison->sortByDesc(fn ($i) => $i['rating']['overall'])->first();

        $comparison = $comparison->map(function (array $item) use ($bestValue, $lowestPrice, $bestRated) {
            if ($lowestPrice && $item['id'] === $lowestPrice['id']) {
                $item['badges'][] = 'Lowest Price';
            }
            if ($bestValue && $item['id'] === $bestValue['id']) {
                $item['badges'][] = 'Best Value';
            }
            if ($item['id'] === $bestRated['id']) {
                $item['badges'][] = 'Best Rated';
            }

            return $item;
        })->sortBy(fn ($i) => [$i['comparable'] ? 0 : 1, $i['unit_price'] ?? $i['price']])->values();

        [$family, $currency, $tax] = $rankedKey !== null ? explode('|', $rankedKey) : [null, null, null];

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $comparison,
                'summary' => [
                    'comparable' => $rankedKey !== null,
                    'basis' => $rankedKey !== null ? [
                        'unit' => $lowestPrice['base_unit'],
                        'currency' => $currency,
                        'tax' => $tax,
                        'description' => sprintf('Price per %s in %s, %s', $lowestPrice['base_unit'], $currency, ['incl' => 'tax included', 'excl' => 'tax excluded', 'unknown' => 'tax basis not stated'][$tax]),
                    ] : null,
                    'excluded' => $comparison->where('comparable', false)->count(),
                    'best_value' => $bestValue['id'] ?? null,
                    'lowest_price' => $lowestPrice['id'] ?? null,
                    'best_rated' => $bestRated['id'],
                    'lowest' => $lowestPrice['price'] ?? null,
                    'highest' => $rankedItems->max('price'),
                    'lowest_unit_price' => $lowestPrice['unit_price'] ?? null,
                    'highest_unit_price' => $rankedItems->max('unit_price'),
                    'saving' => $lowestPrice ? round(($rankedItems->max('unit_price') - $lowestPrice['unit_price']), 4) : null,
                    'currency' => $currency,
                ],
            ],
        ]);
    }

    /** Why an offer is outside the ranked group, in plain words. */
    private static function basisDifference(string $key, string $rankedKey): string
    {
        [$family, $currency, $tax] = explode('|', $key);
        [$rankedFamily, $rankedCurrency, $rankedTax] = explode('|', $rankedKey);

        return match (true) {
            $family !== $rankedFamily => 'Different unit type ('.$family.' vs '.$rankedFamily.'), so it is not ranked.',
            $currency !== $rankedCurrency => 'Different currency ('.$currency.' vs '.$rankedCurrency.') and no exchange rate is set, so it is not ranked.',
            default => 'Different tax basis ('.$tax.' vs '.$rankedTax.'), so it is not ranked.',
        };
    }

    public function recommendations(Request $request, bool $exportAll = false): JsonResponse
    {
        $category = $request->get('category');
        $location = $request->get('location');
        $limit = $exportAll ? PHP_INT_MAX : max(1, min((int) $request->get('limit', 10), 50));

        $query = HardwarePrice::active()
            ->visibleTo($request->user()->organisation_id);

        if ($category) {
            $query->byCategory($category);
        }

        if ($location) {
            $query->byLocation($location);
        }

        // Histories are eager loaded in order; querying them per item was an N+1.
        $items = $query->with(['priceHistories' => fn ($q) => $q->orderBy('recorded_at')])->get();

        $recommendations = $items->map(function ($item) {
            $histories = $item->priceHistories;
            $prices = $histories->pluck('price')->toArray();
            $prices[] = $item->price;

            $rating = $this->calculateRating($item, $prices);

            return [
                'id' => $item->id,
                'item_name' => $item->item_name,
                'brand' => $item->brand,
                'category' => $item->category,
                'specification' => $item->specification,
                'unit' => $item->unit,
                'price' => $item->price,
                'currency' => $item->currency,
                'supplier' => $item->supplier,
                'location' => $item->location,
                'region' => $item->region,
                'source_reference' => $item->source_reference,
                'fetched_at' => $item->fetched_at?->format('Y-m-d H:i'),
                'rating' => $rating,
                'price_history' => [
                    'records' => count($prices),
                    'lowest' => min($prices),
                    'highest' => max($prices),
                    'average' => round(array_sum($prices) / count($prices), 2),
                    'change' => count($prices) > 1 ? round($prices[count($prices) - 1] - $prices[0], 2) : null,
                    'change_percent' => count($prices) > 1 && $prices[0] > 0
                        ? round((($prices[count($prices) - 1] - $prices[0]) / $prices[0]) * 100, 2)
                        : null,
                    'trend' => $this->calculateTrend($prices),
                ],
            ];
        })
            ->sortByDesc(fn ($i) => $i['rating']['overall'])
            ->take($limit)
            ->values();

        return response()->json([
            'success' => true,
            'data' => $recommendations,
        ]);
    }

    public function matchBoqItem(Request $request, int $boqItemId): JsonResponse
    {
        $boqItem = BoqItem::with('boq.project')->findOrFail($boqItemId);

        // BoqPolicy handles both organisation and personal (no organisation) BOQs.
        abort_unless($request->user()->can('view', $boqItem->boq), 403);

        $comparison = $this->matchingService->getPriceComparison($boqItem);

        return response()->json([
            'success' => true,
            'data' => $comparison,
        ]);
    }

    public function applyPrice(Request $request, int $boqItemId): JsonResponse
    {
        $user = $request->user()->fresh();
        abort_unless($user->hasPermission('boq.edit'), 403);

        $request->validate([
            'hardware_price_id' => 'required|exists:hardware_prices,id',
        ]);

        $boqItem = BoqItem::with('boq.project')->findOrFail($boqItemId);

        abort_unless($user->can('update', $boqItem->boq), 403);

        if ($boqItem->status === 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'This item is approved, so its rate cannot be changed. Create a BOQ revision to change it.',
            ], 422);
        }

        $hardwarePrice = HardwarePrice::findOrFail($request->hardware_price_id);
        // Another organisation's private price list must not be readable through a BOQ item.
        abort_unless($hardwarePrice->isVisibleTo($user->organisation_id), 403);

        $this->matchingService->applyManualPrice($boqItem, $hardwarePrice, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Market price applied to BOQ item',
            'data' => $boqItem->fresh(),
        ]);
    }

    /**
     * Fetch the latest prices for every active category. This asks the AI about
     * many items and takes minutes, so it runs after the response is sent (no
     * queue worker needed) and the app gets an answer straight away. Access is
     * limited by the route (hardware-prices.manage).
     */
    public function fetchNow(Request $request): JsonResponse
    {
        $organisationId = HardwarePrice::ownerOrganisationFor($request->user());
        $lockKey = self::FETCH_LOCK.($organisationId ?? 'general');

        if (! \Illuminate\Support\Facades\Cache::add($lockKey, now()->toIso8601String(), now()->addMinutes(30))) {
            return response()->json([
                'success' => true,
                'status' => 'running',
                'message' => 'Prices are already being fetched. New prices appear in the list as they arrive.',
                'data' => ['status' => 'running', 'fetched' => 0, 'created' => 0, 'updated' => 0, 'errors' => []],
            ], 202);
        }

        $service = $this->fetchingService;
        dispatch(function () use ($service, $organisationId, $lockKey) {
            @set_time_limit(0);
            ignore_user_abort(true);

            try {
                $results = $service->fetchDailyPrices(organisationId: $organisationId);
                \Illuminate\Support\Facades\Cache::put(self::FETCH_RESULT.($organisationId ?? 'general'), $results + ['finished_at' => now()->toIso8601String()], now()->addDay());
            } catch (\Throwable $exception) {
                report($exception);
            } finally {
                \Illuminate\Support\Facades\Cache::forget($lockKey);
            }
        })->afterResponse();

        return response()->json([
            'success' => true,
            'status' => 'started',
            'message' => 'Fetching the latest prices. This takes a few minutes; new prices appear in the list as they arrive.',
            'data' => ['status' => 'started', 'fetched' => 0, 'created' => 0, 'updated' => 0, 'errors' => []],
        ], 202);
    }

    /** GET hardware-prices/fetch-status: whether a fetch is running and the last result. */
    public function fetchStatus(Request $request): JsonResponse
    {
        $key = HardwarePrice::ownerOrganisationFor($request->user()) ?? 'general';

        return response()->json([
            'success' => true,
            'data' => [
                'running' => \Illuminate\Support\Facades\Cache::has(self::FETCH_LOCK.$key),
                'last' => \Illuminate\Support\Facades\Cache::get(self::FETCH_RESULT.$key),
            ],
        ]);
    }

    private const FETCH_LOCK = 'hardware-price-fetch-running-';

    private const FETCH_RESULT = 'hardware-price-fetch-last-';

    public function statistics(Request $request): JsonResponse
    {
        $orgId = $request->user()->organisation_id;

        $totalItems = HardwarePrice::visibleTo($orgId)->where('is_active', true)->count();
        $todayPrices = HardwarePrice::visibleTo($orgId)
            ->where('is_active', true)
            ->whereDate('fetched_at', today())
            ->count();
        $suppliers = HardwarePrice::visibleTo($orgId)
            ->where('is_active', true)
            ->distinct('supplier')
            ->count('supplier');

        $avgChange = HardwarePrice::visibleTo($orgId)
            ->where('is_active', true)
            ->whereNotNull('price_change_percent')
            ->avg('price_change_percent') ?? 0;

        $lowestOpportunities = HardwarePrice::visibleTo($orgId)
            ->where('is_active', true)
            ->whereRaw('price < (SELECT AVG(price) FROM hardware_prices hp2 WHERE hp2.category = hardware_prices.category AND (hp2.organisation_id IS NULL OR hp2.organisation_id = ?))', [$orgId])
            ->count();

        // Project has no visibleTo() scope (that is HardwarePrice's); use the project access rules.
        $boqItemsWithMatches = BoqItem::whereHas('boq.project', fn ($q) => $q->accessibleTo($request->user()))
            ->whereNotNull('ai_suggested_rate')
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'items_tracked' => $totalItems,
                'prices_updated_today' => $todayPrices,
                'average_price_change' => round($avgChange, 2),
                'suppliers_tracked' => $suppliers,
                'lowest_price_opportunities' => $lowestOpportunities,
                'boq_items_with_updated_prices' => $boqItemsWithMatches,
            ],
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $organisationId = $request->user()->organisation_id;
        $counts = HardwarePrice::visibleTo($organisationId)
            ->where('is_active', true)
            ->selectRaw('category, COUNT(*) AS total')
            ->groupBy('category')
            ->pluck('total', 'category');

        // Every managed category (even without prices yet), then any other category in use.
        $names = collect(\App\Support\Categories::materialNames($organisationId))
            ->merge($counts->keys())
            ->filter()
            ->unique(fn ($name) => mb_strtolower(trim($name)));

        $categories = $names->map(fn ($name) => [
            'name' => $name,
            'count' => (int) ($counts->first(fn ($total, $category) => mb_strtolower(trim((string) $category)) === mb_strtolower(trim($name))) ?? 0),
        ])->values();

        return response()->json([
            'success' => true,
            'data' => $categories,
        ]);
    }

    /**
     * Distinct values for the price list filters (suppliers, locations, brands).
     */
    public function filters(Request $request): JsonResponse
    {
        $base = HardwarePrice::active()->visibleTo($request->user()->organisation_id);

        $distinct = fn (string $column) => (clone $base)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->map(fn ($value) => trim((string) $value))
            ->unique()
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'suppliers' => $distinct('supplier'),
                'locations' => $distinct('location'),
                'regions' => $distinct('region'),
                'brands' => $distinct('brand'),
            ],
        ]);
    }

    private function calculateTrend(array $prices): string
    {
        if (count($prices) < 2) {
            return 'stable';
        }

        $recent = array_slice($prices, -3);
        $older = array_slice($prices, 0, 3);

        $recentAvg = array_sum($recent) / count($recent);
        $olderAvg = array_sum($older) / count($older);

        if ($olderAvg == 0) {
            return 'stable';
        }

        $change = (($recentAvg - $olderAvg) / $olderAvg) * 100;

        if ($change > 5) {
            return 'rising';
        }
        if ($change < -5) {
            return 'falling';
        }

        return 'stable';
    }

    private function calculateRating(HardwarePrice $item, array $prices): array
    {
        $currentPrice = (float) $item->price;
        $avgPrice = array_sum($prices) / max(count($prices), 1);
        $minPrice = min($prices);
        $maxPrice = max($prices);
        $priceStability = $maxPrice > 0 ? 1 - (($maxPrice - $minPrice) / $maxPrice) : 1;
        $age = $item->fetched_at ? $item->fetched_at->diffInDays(now()) : 30;
        $dataFreshness = $age <= 7 ? 1 : max(0, 1 - ($age / 30));

        $priceScore = $avgPrice <= 0 || $currentPrice <= $avgPrice ? 100 : max(0, 100 - (($currentPrice - $avgPrice) / $avgPrice) * 50);
        $stabilityScore = $priceStability * 100;
        $freshnessScore = $dataFreshness * 100;
        $supplierScore = 75;
        $availabilityScore = 80;

        $overall = (int) round(
            ($priceScore * 0.35) +
            ($stabilityScore * 0.25) +
            ($freshnessScore * 0.20) +
            ($supplierScore * 0.10) +
            ($availabilityScore * 0.10)
        );

        return [
            'overall' => $overall,
            'value_score' => (int) round($priceScore),
            'stability_score' => (int) round($stabilityScore),
            'freshness_score' => (int) round($freshnessScore),
            'supplier_score' => $supplierScore,
            'availability_score' => $availabilityScore,
            'factors' => [
                'price_vs_average' => $currentPrice <= $avgPrice ? 'Below average price' : 'Above average price',
                'price_stability' => $priceStability > 0.8 ? 'Very stable' : ($priceStability > 0.5 ? 'Moderately stable' : 'Volatile'),
                'data_freshness' => $dataFreshness > 0.8 ? 'Very recent' : ($dataFreshness > 0.5 ? 'Recent' : 'Outdated'),
                'supplier_reliability' => 'Assumed reliable',
                'availability' => 'Good availability',
            ],
        ];
    }
}
