<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HardwarePrice extends Model
{
    use HasFactory;

    public const TYPE_HARDWARE = 'hardware';

    public const TYPE_FACTORY = 'factory';

    /** Review of AI-collected prices: pending ones are not used for automatic BOQ pricing. */
    public const REVIEW_VERIFIED = 'verified';

    public const REVIEW_PENDING = 'pending';

    protected $fillable = [
        'organisation_id',
        'hardware_category_id',
        'item_name',
        'material_code',
        'brand',
        'category',
        'price_type',
        'specification',
        'unit',
        'price',
        'currency',
        'supplier',
        'supplier_id',
        'location',
        'region',
        'source_url',
        'source_reference',
        'fetched_at',
        'valid_until',
        'tax_inclusive',
        'delivery_terms',
        'last_verified_at',
        'is_active',
        'review_status',
        'reviewed_by',
        'reviewed_at',
        'ai_metadata',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'previous_price' => 'decimal:2',
        'price_change' => 'decimal:2',
        'price_change_percent' => 'decimal:2',
        'price_changed_at' => 'datetime',
        'fetched_at' => 'datetime',
        'last_verified_at' => 'datetime',
        'valid_until' => 'date',
        'tax_inclusive' => 'boolean',
        'reviewed_at' => 'datetime',
        'is_active' => 'boolean',
        'ai_metadata' => 'array',
    ];

    /** A price without a region takes it from its supplier or its location. */
    protected static function booted(): void
    {
        static::saving(function (self $price) {
            if (blank($price->region) && ($price->isDirty('location') || $price->isDirty('supplier_id') || ! $price->exists)) {
                $price->region = self::guessRegion($price->location, $price->supplier_id);
            }

            // Remember the last change, so "Price Change" and change % are always current.
            if ($price->exists && $price->isDirty('price') && $price->getOriginal('price') !== null) {
                $previous = (float) $price->getOriginal('price');
                $change = round((float) $price->price - $previous, 2);

                if ($change != 0.0) {
                    $price->previous_price = $previous;
                    $price->price_change = $change;
                    $price->price_change_percent = $previous != 0.0 ? round($change / $previous * 100, 2) : null;
                    $price->price_changed_at = now();
                }
            }
        });
    }

    /**
     * The region of a location: the supplier's region, else the region of a
     * supplier or price already recorded at that location. A location that is
     * itself a known region name is its own region.
     */
    public static function guessRegion(?string $location, ?int $supplierId = null): ?string
    {
        if ($supplierId && filled($region = Supplier::whereKey($supplierId)->value('region'))) {
            return trim($region);
        }

        $location = trim((string) $location);
        if ($location === '') {
            return null;
        }
        $lower = mb_strtolower($location);

        $region = Supplier::whereRaw('LOWER(location) = ?', [$lower])->whereNotNull('region')->where('region', '!=', '')->value('region')
            ?? self::query()->whereRaw('LOWER(location) = ?', [$lower])->whereNotNull('region')->where('region', '!=', '')->value('region')
            ?? Supplier::whereRaw('LOWER(region) = ?', [$lower])->value('region');

        return filled($region) ? mb_substr(trim($region), 0, 100) : null;
    }

    /** Distinct regions of the given prices (for the filters). */
    public static function regionsOf(\Illuminate\Database\Eloquent\Builder $query): array
    {
        return (clone $query)->whereNotNull('region')->where('region', '!=', '')
            ->distinct()->orderBy('region')->pluck('region')->filter()->values()->all();
    }

    /**
     * Prices a viewer can use: general market prices (no organisation, kept by
     * the platform admins) plus the viewer's organisation's own prices.
     */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, ?int $organisationId): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($inner) use ($organisationId) {
            $inner->whereNull($inner->qualifyColumn('organisation_id'));

            if ($organisationId !== null) {
                $inner->orWhere($inner->qualifyColumn('organisation_id'), $organisationId);
            }
        });
    }

    /** Prices owned (editable) by an organisation; null = the general market prices. */
    public function scopeOwnedBy(\Illuminate\Database\Eloquent\Builder $query, ?int $organisationId): \Illuminate\Database\Eloquent\Builder
    {
        return $organisationId === null
            ? $query->whereNull($query->qualifyColumn('organisation_id'))
            : $query->where($query->qualifyColumn('organisation_id'), $organisationId);
    }

    /**
     * Prices a user may edit: super admins the general prices and their own
     * organisation's, everyone else only their organisation's.
     */
    public function scopeManageableBy(\Illuminate\Database\Eloquent\Builder $query, ?User $user): \Illuminate\Database\Eloquent\Builder
    {
        if ($user?->isSuperAdmin()) {
            return $query->visibleTo($user->organisation_id);
        }

        return $query->where($query->qualifyColumn('organisation_id'), $user?->organisation_id ?? 0);
    }

    /**
     * Where a user's new or edited prices belong: super admins keep the general
     * market prices, everyone else their own organisation's.
     */
    public static function ownerOrganisationFor(?User $user): ?int
    {
        if ($user === null || $user->isSuperAdmin()) {
            return null;
        }

        return $user->organisation_id;
    }

    public function isGeneral(): bool
    {
        return $this->organisation_id === null;
    }

    public function isVisibleTo(?int $organisationId): bool
    {
        return $this->organisation_id === null || $this->organisation_id === $organisationId;
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(
            Organisation::class
        );
    }

    public function hardwareCategory(): BelongsTo
    {
        return $this->belongsTo(
            HardwareCategory::class
        );
    }

    public function supplierRecord(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function priceHistories(): HasMany
    {
        return $this->hasMany(
            PriceHistory::class
        );
    }

    public function boqItems(): HasMany
    {
        return $this->hasMany(
            BoqItem::class
        );
    }

    public function latestHistory(): HasMany
    {
        return $this
            ->hasMany(
                PriceHistory::class
            )
            ->latest(
                'recorded_at'
            );
    }

    /** Active prices a person has accepted: the only ones used to price BOQ items automatically. */
    public function scopeUsableForPricing($query)
    {
        return $query->where('is_active', true)->where('review_status', self::REVIEW_VERIFIED);
    }

    /**
     * Past its validity date, or not updated for config('boqs.price_stale_days') days.
     */
    public function isStale(): bool
    {
        if ($this->valid_until !== null) {
            return $this->valid_until->isBefore(today());
        }

        $date = $this->last_verified_at ?? $this->fetched_at;

        return $date === null || $date->lt(now()->subDays((int) config('boqs.price_stale_days', 90)));
    }

    /** Details a buyer needs that this price does not record. @return list<string> */
    public function missingDetails(): array
    {
        return array_keys(array_filter([
            'supplier' => blank($this->supplier),
            'location' => blank($this->location),
            'unit' => blank($this->unit),
            'quote date' => $this->fetched_at === null,
            'validity' => $this->valid_until === null,
            'tax basis' => $this->tax_inclusive === null,
            'delivery terms' => blank($this->delivery_terms),
        ]));
    }

    /** AI confidence (0–100) when the price was collected by the scanner, else null. */
    public function aiConfidencePercent(): ?int
    {
        $confidence = $this->ai_metadata['confidence'] ?? null;
        if (! is_numeric($confidence)) {
            return null;
        }

        return (int) round((float) $confidence <= 1 ? (float) $confidence * 100 : (float) $confidence);
    }

    public function scopeActive($query)
    {
        return $query->where(
            'is_active',
            true
        );
    }

    public function scopeByPriceType(
        $query,
        string $priceType
    ) {
        return $query->where(
            'price_type',
            $priceType
        );
    }

    public function scopeByCategory(
        $query,
        string|int $category
    ) {
        if (is_numeric($category)) {
            return $query->where(
                'hardware_category_id',
                (int) $category
            );
        }

        return $query->where(
            'category',
            $category
        );
    }

    public function scopeBySupplier(
        $query,
        string $supplier
    ) {
        return $query->where(
            'supplier',
            $supplier
        );
    }

    public function scopeByLocation(
        $query,
        string $location
    ) {
        // A region name (e.g. "Central") matches every location in that region.
        return $query->where(fn ($q) => $q
            ->where('location', $location)
            ->orWhere('region', $location));
    }

    public function scopeInRegion($query, string $region)
    {
        return $query->where('region', $region);
    }

    /** Partial search on the location or its region. */
    public function scopeLocationLike($query, string $term)
    {
        $like = '%'.trim($term).'%';

        return $query->where(fn ($q) => $q->where('location', 'like', $like)->orWhere('region', 'like', $like));
    }

    public function scopeSearch(
        $query,
        string $term
    ) {
        return $query->where(
            function ($query) use ($term) {
                $query
                    ->where(
                        'item_name',
                        'like',
                        "%{$term}%"
                    )
                    ->orWhere(
                        'brand',
                        'like',
                        "%{$term}%"
                    )
                    ->orWhere(
                        'specification',
                        'like',
                        "%{$term}%"
                    )
                    ->orWhere(
                        'category',
                        'like',
                        "%{$term}%"
                    )
                    ->orWhere(
                        'supplier',
                        'like',
                        "%{$term}%"
                    )
                    ->orWhereHas(
                        'hardwareCategory',
                        fn ($category) =>
                            $category->where(
                                'name',
                                'like',
                                "%{$term}%"
                            )
                    );
            }
        );
    }

    public function getPriceTypeLabelAttribute(): string
    {
        return match (
            $this->price_type
        ) {
            self::TYPE_FACTORY =>
                'Factory Price',

            default =>
                'Hardware Price',
        };
    }

    public function getLowestPriceAttribute(): float
    {
        return (float) (
            $this
                ->priceHistories()
                ->min('price')
            ?? $this->price
        );
    }

    public function getHighestPriceAttribute(): float
    {
        return (float) (
            $this
                ->priceHistories()
                ->max('price')
            ?? $this->price
        );
    }

    public function getAveragePriceAttribute(): float
    {
        return (float) (
            $this
                ->priceHistories()
                ->avg('price')
            ?? $this->price
        );
    }

    /**
     * Recorded prices summarised per calendar month, newest month first, so users
     * can see how the price moved month to month. Months with no recordings are
     * included (records = 0) so gaps are visible rather than hidden.
     *
     * @return \Illuminate\Support\Collection<int, array{month: \Carbon\CarbonImmutable, records: int, low: ?float, high: ?float, average: ?float, opening: ?float, closing: ?float, change: ?float, change_percent: ?float}>
     */
    public function monthlyHistory(int $months = 12): \Illuminate\Support\Collection
    {
        $months = max(1, min($months, 60));
        $start = \Carbon\CarbonImmutable::now()->startOfMonth()->subMonths($months - 1);

        $grouped = $this->priceHistories()
            ->where('recorded_at', '>=', $start)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get(['price', 'recorded_at'])
            ->groupBy(fn (PriceHistory $history) => $history->recorded_at->format('Y-m'));

        // Average of the month before the window, so the oldest month shown has a change too.
        $previousAverage = $this->priceHistories()
            ->where('recorded_at', '>=', $start->subMonth())
            ->where('recorded_at', '<', $start)
            ->avg('price');
        $previousAverage = $previousAverage !== null ? (float) $previousAverage : null;

        $rows = collect();
        for ($month = $start; $month->lessThanOrEqualTo(\Carbon\CarbonImmutable::now()); $month = $month->addMonth()) {
            $prices = ($grouped->get($month->format('Y-m')) ?? collect())->map(fn ($h) => (float) $h->price);
            $average = $prices->isNotEmpty() ? $prices->avg() : null;

            $change = $average !== null && $previousAverage !== null ? $average - $previousAverage : null;

            $rows->push([
                'month' => $month,
                'records' => $prices->count(),
                'low' => $prices->isNotEmpty() ? $prices->min() : null,
                'high' => $prices->isNotEmpty() ? $prices->max() : null,
                'average' => $average,
                'opening' => $prices->first(),
                'closing' => $prices->last(),
                'change' => $change,
                'change_percent' => $change !== null && $previousAverage != 0.0 ? $change / $previousAverage * 100 : null,
            ]);

            if ($average !== null) {
                $previousAverage = $average;
            }
        }

        return $rows->reverse()->values();
    }
}
