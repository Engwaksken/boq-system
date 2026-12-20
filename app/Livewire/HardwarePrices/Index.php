<?php

declare(strict_types=1);

namespace App\Livewire\HardwarePrices;

use App\Livewire\Concerns\WithBulkSelection;
use App\Models\HardwareCategory;
use App\Models\HardwareItem;
use App\Models\HardwarePrice;
use App\Services\HardwarePriceCsvImporter;
use App\Services\HardwarePriceManager;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;

#[Layout('layouts.app')]
class Index extends Component
{
    use \App\Livewire\Concerns\ExportsTables;
    use WithBulkSelection;
    use WithFileUploads;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $priceType = '';

    #[Url]
    public ?string $category = null;

    #[Url]
    public ?string $supplier = null;

    /** Location search: part of a location or region name. */
    #[Url]
    public ?string $location = null;

    #[Url]
    public ?string $region = null;

    #[Url]
    public ?string $brand = null;

    /** '', 'today' or 'week': prices fetched or verified in that period. */
    #[Url(except: '')]
    public string $updated = '';

    /** latest, price_asc, price_desc, name */
    #[Url(except: 'latest')]
    public string $sort = 'latest';

    public string $status = 'active';

    /** '' = all, 'general' = shared market prices, 'mine' = my organisation's own prices. */
    #[Url(except: '')]
    public string $source = '';

    /** Only prices the user has bookmarked (their saved favourites). */
    #[Url(except: false)]
    public bool $bookmarked = false;

    public ?int $editingId = null;

    /** Possible duplicates found when adding a price; saving again confirms it is new. */
    public array $possibleDuplicates = [];

    public bool $duplicateConfirmed = false;

    public bool $showForm = false;

    public array $form = [];

    public $csvFile;

    public ?array $importSummary = null;

    public string $categoryChoice = '';

    public string $itemChoice = '';

    private const OTHER = '__other__';

    public function mount(): void
    {
        $this->resetForm();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPriceType(): void
    {
        $this->resetPage();
    }

    public function updatedCategory(): void
    {
        $this->resetPage();
    }

    public function updatedSupplier(): void
    {
        $this->resetPage();
    }

    public function updatedBrand(): void
    {
        $this->resetPage();
    }

    public function updatedUpdated(): void
    {
        $this->resetPage();
    }

    public function updatedSort(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'priceType', 'category', 'supplier', 'location', 'region', 'brand', 'updated', 'sort', 'source', 'bookmarked']);
        $this->resetPage();
    }

    public function updatedLocation(): void
    {
        $this->resetPage();
    }

    public function updatedRegion(): void
    {
        // A location from another region would hide everything.
        $this->location = null;
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedBookmarked(): void
    {
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        if (! in_array($this->source, ['', 'general', 'mine'], true)) {
            $this->source = '';
        }

        $this->resetPage();
    }

    public function updatedCategoryChoice(string $value): void
    {
        $this->form['category'] = $value === self::OTHER ? '' : $value;
        $this->itemChoice = '';
        $this->form['item_name'] = '';
    }

    public function updatedItemChoice(string $value): void
    {
        $this->form['item_name'] = $value === self::OTHER ? '' : $value;
    }

    /**
     * Categories offered in the price form: managed categories plus any already in use.
     *
     * @return list<string>
     */
    private function categoryOptions(?int $organisationId): array
    {
        return HardwareCategory::active()
            ->where(fn ($q) => $q->whereNull('organisation_id')->orWhere('organisation_id', $organisationId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name')
            ->merge(
                HardwarePrice::query()
                    ->visibleTo($organisationId)
                    ->distinct()
                    ->pluck('category')
            )
            ->filter()
            ->unique(fn ($name) => mb_strtolower(trim($name)))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Items offered for a category: the category's default items plus recorded items.
     *
     * @return list<string>
     */
    private function itemOptions(?int $organisationId, string $category): array
    {
        if ($category === '') {
            return [];
        }

        $defaults = HardwareItem::query()
            ->active()
            ->whereHas('category', fn ($q) => $q
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($category)])
                ->where(fn ($w) => $w->whereNull('organisation_id')->orWhere('organisation_id', $organisationId)))
            ->orderBy('sort_order')
            ->pluck('name');

        return $defaults
            ->merge(
                HardwarePrice::query()
                    ->visibleTo($organisationId)
                    ->where('category', $category)
                    ->distinct()
                    ->pluck('item_name')
            )
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->unique(fn ($name) => mb_strtolower(trim($name)))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function syncChoicesFromForm(?int $organisationId): void
    {
        $category = (string) ($this->form['category'] ?? '');
        $item = (string) ($this->form['item_name'] ?? '');

        $this->categoryChoice = $category === ''
            ? ''
            : (in_array($category, $this->categoryOptions($organisationId), true) ? $category : self::OTHER);

        $this->itemChoice = $item === ''
            ? ''
            : (in_array($item, $this->itemOptions($organisationId, $category), true) ? $item : self::OTHER);
    }

    public function createPrice(): void
    {
        $this->possibleDuplicates = [];
        $this->duplicateConfirmed = false;
        $this->managementUser();

        $this->resetForm();

        $this->showForm = true;
    }

    public function editPrice(
        int $id
    ): void {
        $user =
            $this->managementUser();

        $price =
            HardwarePrice::query()
                ->manageableBy($user)
                ->findOrFail($id);

        $this->editingId =
            $price->id;

        $this->form = [
            'item_name' =>
                $price->item_name,

            'brand' =>
                $price->brand,

            'category' =>
                $price->category,

            'price_type' =>
                $price->price_type
                ?? HardwarePrice::TYPE_HARDWARE,

            'specification' =>
                $price->specification,

            'unit' =>
                $price->unit,

            'price' =>
                $price->price,

            'currency' =>
                $price->currency,

            'supplier' =>
                $price->supplier,

            'location' =>
                $price->location,

            'region' =>
                $price->region,

            'source_url' =>
                $price->source_url,

            'source_reference' =>
                $price->source_reference,

            'material_code' => $price->material_code,
            'valid_until' => $price->valid_until?->toDateString(),
            'tax_inclusive' => $price->tax_inclusive === null ? '' : ($price->tax_inclusive ? '1' : '0'),
            'delivery_terms' => $price->delivery_terms,

            'fetched_at' =>
                $price
                    ->fetched_at
                    ?->format(
                        'Y-m-d\TH:i'
                    ),

            'is_active' =>
                $price->is_active,
        ];

        $this->syncChoicesFromForm($user->organisation_id);

        $this->resetValidation();

        $this->showForm = true;
    }

    public function updatedForm(): void
    {
        // Any change to the form needs the duplicate check again.
        $this->duplicateConfirmed = false;
        $this->possibleDuplicates = [];
    }

    public function save(
        HardwarePriceManager $manager
    ): void {
        $user =
            $this->managementUser();

        if (! $this->editingId && ! $this->duplicateConfirmed) {
            $matches = app(\App\Services\PriceDuplicateFinder::class)
                ->similarTo($this->form, HardwarePrice::ownerOrganisationFor($user));

            if ($matches->isNotEmpty()) {
                $this->possibleDuplicates = $matches->map(fn ($match) => [
                    'id' => $match['price']->id,
                    'item_name' => $match['price']->item_name,
                    'price' => (float) $match['price']->price,
                    'currency' => $match['price']->currency,
                    'similarity' => $match['similarity'],
                ])->all();
                $this->duplicateConfirmed = true;

                return;
            }
        }

        try {
            if ($this->editingId) {
                $price =
                    HardwarePrice::query()
                        ->manageableBy($user)
                        ->findOrFail(
                            $this->editingId
                        );

                $manager->update(
                    $price->organisation_id,
                    $price,
                    $this->form
                );

                session()->flash(
                    'hardware-price-message',
                    'Price updated successfully.'
                );
            } else {
                $manager->create(
                    HardwarePrice::ownerOrganisationFor($user),
                    $this->form
                );

                session()->flash(
                    'hardware-price-message',
                    'Price created successfully.'
                );
            }
        } catch (
            ValidationException $exception
        ) {
            foreach (
                $exception->errors()
                as $field => $messages
            ) {
                $this->addError(
                    "form.{$field}",
                    $messages[0]
                );
            }

            return;
        }

        $this->cancelForm();
    }

    public function cancelForm(): void
    {
        $this->possibleDuplicates = [];
        $this->duplicateConfirmed = false;
        $this->showForm = false;

        $this->resetForm();

        $this->resetValidation();
    }

    public function bulkDelete(): void
    {
        $this->deleteSelectedUnlessInUse(HardwarePrice::class, ['boqItems'], 'hardware-price-message', fn ($query) => $query->manageableBy($this->managementUser()));
    }

    public function bulkSetActive(
        bool $active,
        HardwarePriceManager $manager
    ): void {
        $user = $this->managementUser();

        $prices = HardwarePrice::query()
            ->manageableBy($user)
            ->whereKey($this->selectedIds())
            ->where('is_active', ! $active)
            ->get();

        foreach ($prices as $price) {
            $active
                ? $manager->activate($price->organisation_id, $price)
                : $manager->deactivate($price->organisation_id, $price);
        }

        $this->finishBulkAction($prices->count(), $active ? 'activated' : 'deactivated', 'hardware-price-message');
    }

    /** Mark the selected AI-collected prices as checked, so BOQ pricing can use them. */
    public function bulkVerify(): void
    {
        $user = $this->managementUser();

        $count = HardwarePrice::query()
            ->manageableBy($user)
            ->whereKey($this->selectedIds())
            ->where('review_status', HardwarePrice::REVIEW_PENDING)
            ->update([
                'review_status' => HardwarePrice::REVIEW_VERIFIED,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'last_verified_at' => now(),
            ]);

        $this->finishBulkAction($count, 'marked as reviewed', 'hardware-price-message');
    }

    public function bulkBookmark(): void
    {
        $user = auth()->user();

        $prices = HardwarePrice::query()
            ->visibleTo($user->organisation_id)
            ->whereKey($this->selectedIds())
            ->get();

        foreach ($prices as $price) {
            $user->hardwareBookmarks()->firstOrCreate([
                'hardware_price_id' => $price->id,
                'location' => $price->location ?: 'Any location',
            ]);
        }

        $this->finishBulkAction($prices->count(), 'bookmarked', 'hardware-price-message');
    }

    public function toggleActive(
        int $id,
        HardwarePriceManager $manager
    ): void {
        $user =
            $this->managementUser();

        $price =
            HardwarePrice::query()
                ->manageableBy($user)
                ->findOrFail($id);

        $wasActive =
            (bool) $price->is_active;

        if ($wasActive) {
            $manager->deactivate(
                $price->organisation_id,
                $price
            );
        } else {
            $manager->activate(
                $price->organisation_id,
                $price
            );
        }

        session()->flash(
            'hardware-price-message',
            $wasActive
                ? 'Price deactivated.'
                : 'Price activated.'
        );
    }

    /** Import panel: upload → preview (nothing saved) → confirm. */
    public bool $showImport = false;

    /** Dry-run result shown before importing. */
    public ?array $importPreview = null;

    /** Rows the user unticked in the preview (left out of the import). */
    public array $skipRows = [];

    public function openImport(): void
    {
        $this->managementUser();
        $this->reset(['csvFile', 'importPreview', 'importSummary', 'skipRows']);
        $this->resetValidation();
        $this->showImport = true;
    }

    /** Read the file and show what would be created, updated, skipped or rejected. */
    public function previewCsv(HardwarePriceCsvImporter $importer): void
    {
        $user = $this->managementUser();
        $this->validate(['csvFile' => ['required', 'file', 'max:5120', 'extensions:csv,txt']]);

        try {
            $this->importPreview = $importer->import($this->csvFile->getRealPath(), HardwarePrice::ownerOrganisationFor($user), dryRun: true);
            $this->skipRows = [];
        } catch (RuntimeException $exception) {
            $this->addError('csvFile', $exception->getMessage());
        }
    }

    /** Import the previewed file, leaving out unticked rows and rows with errors. */
    public function importCsv(HardwarePriceCsvImporter $importer): void
    {
        $user = $this->managementUser();
        abort_if($this->importPreview === null || $this->csvFile === null, 422);

        $started = microtime(true);
        try {
            $this->importSummary = $importer->import(
                $this->csvFile->getRealPath(),
                HardwarePrice::ownerOrganisationFor($user),
                skipRows: array_values(array_map('intval', $this->skipRows)),
            );
        } catch (RuntimeException $exception) {
            $this->addError('csvFile', $exception->getMessage());

            return;
        }

        \App\Support\Activity::record(
            count($this->importSummary['errors']) > 0 && ($this->importSummary['created'] + $this->importSummary['updated']) === 0 ? 'import.failed' : 'import.completed',
            null, null, null, [
                'kind' => 'price_csv',
                'rows' => $this->importSummary['created'] + $this->importSummary['updated'],
                'created' => $this->importSummary['created'],
                'updated' => $this->importSummary['updated'],
                'skipped' => $this->importSummary['skipped'],
                'failed' => count($this->importSummary['errors']),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ],
        );

        $this->reset(['csvFile', 'importPreview', 'skipRows']);
        session()->flash('hardware-price-message', __(':created created, :updated updated, :skipped skipped, :failed with errors.', [
            'created' => $this->importSummary['created'], 'updated' => $this->importSummary['updated'],
            'skipped' => $this->importSummary['skipped'], 'failed' => count($this->importSummary['errors']),
        ]));
    }

    public function downloadImportErrors()
    {
        $this->managementUser();
        $errors = $this->importSummary['errors'] ?? $this->importPreview['errors'] ?? [];

        return response()->streamDownload(fn () => print HardwarePriceCsvImporter::errorsCsv($errors), 'price-import-corrections.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function downloadCsvTemplate()
    {
        $this->managementUser();

        $guide = HardwarePriceCsvImporter::fieldGuide();

        return response()->streamDownload(function () use ($guide) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_column($guide, 0), ',', '"', '');
            fputcsv($out, \App\Support\CsvSafe::row(array_column($guide, 3)), ',', '"', '');
            fclose($out);
        }, 'hardware-factory-prices-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Column definitions for the template: name, required, meaning, example. */
    public function downloadFieldGuide()
    {
        $this->managementUser();

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['column', 'required', 'meaning', 'example'], ',', '"', '');
            foreach (HardwarePriceCsvImporter::fieldGuide() as $row) {
                fputcsv($out, \App\Support\CsvSafe::row($row), ',', '"', '');
            }
            fclose($out);
        }, 'hardware-prices-field-guide.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Bookmark a hardware price at its own location, or remove that bookmark.
     */
    public function toggleBookmark(int $priceId): void
    {
        $user = auth()->user();

        $price = HardwarePrice::query()
            ->visibleTo($user->organisation_id)
            ->findOrFail($priceId);

        $location = $price->location ?: 'Any location';

        $bookmark = $user->hardwareBookmarks()
            ->where('hardware_price_id', $price->id)
            ->where('location', $location)
            ->first();

        if ($bookmark) {
            $bookmark->delete();

            session()->flash('hardware-price-message', 'Bookmark removed.');

            return;
        }

        $user->hardwareBookmarks()->create([
            'hardware_price_id' => $price->id,
            'location' => $location,
        ]);

        session()->flash('hardware-price-message', 'Hardware price bookmarked. View it under Profile → Hardware Bookmarks.');
    }

    public function render()
    {
        $user =
            auth()
                ->user()
                ->fresh();

        $organisationId =
            $user->organisation_id;

        $canManage =
            $user->hasPermission(
                'hardware-prices.manage'
            );

        $baseQuery =
            HardwarePrice::query()
                ->visibleTo($organisationId);

        $prices =
            (clone $baseQuery)
                ->when(
                    ! $canManage
                    || $this->status === 'active',
                    fn ($query) =>
                        $query->where(
                            'is_active',
                            true
                        )
                )
                // AI-collected prices waiting for a person to check them.
                ->when(
                    $canManage && $this->status === 'review',
                    fn ($query) => $query->where('review_status', HardwarePrice::REVIEW_PENDING)
                )
                ->when(
                    $canManage
                    && $this->status === 'inactive',
                    fn ($query) =>
                        $query->where(
                            'is_active',
                            false
                        )
                )
                ->when(
                    $this->source === 'general',
                    fn ($query) => $query->whereNull('organisation_id')
                )
                ->when(
                    $this->bookmarked,
                    fn ($query) => $query->whereIn('id', auth()->user()->hardwareBookmarks()->select('hardware_price_id'))
                )
                ->when(
                    $this->source === 'mine' && $organisationId !== null,
                    fn ($query) => $query->where('organisation_id', $organisationId)
                )
                ->when(
                    $this->priceType !== '',
                    fn ($query) =>
                        $query->where(
                            'price_type',
                            $this->priceType
                        )
                )
                ->when(
                    $this->search !== '',
                    fn ($query) =>
                        $query->search(
                            $this->search
                        )
                )
                ->when(
                    $this->category,
                    fn ($query) =>
                        $query->byCategory(
                            $this->category
                        )
                )
                ->when(
                    $this->supplier,
                    fn ($query) =>
                        $query->bySupplier(
                            $this->supplier
                        )
                )
                ->when(
                    filled($this->region),
                    fn ($query) => $query->inRegion($this->region)
                )
                ->when(
                    filled(trim((string) $this->location)),
                    fn ($query) => $query->locationLike($this->location)
                )
                ->when(
                    filled($this->brand),
                    fn ($query) => $query->where('brand', $this->brand)
                )
                ->when(
                    in_array($this->updated, ['today', 'week'], true),
                    function ($query) {
                        $since = $this->updated === 'today' ? now()->startOfDay() : now()->startOfWeek();

                        $query->where(fn ($q) => $q->where('fetched_at', '>=', $since)->orWhere('last_verified_at', '>=', $since));
                    }
                )
                ->tap(fn ($query) => match ($this->sort) {
                    'price_asc' => $query->orderBy('price'),
                    'price_desc' => $query->orderByDesc('price'),
                    'name' => $query->orderBy('item_name'),
                    default => $query->orderByDesc('fetched_at'),
                })
                ->paginate($this->exportPageSize(20));

        // Lowest / highest active price for each item on this page (same unit and currency).
        $extremes = $prices->isEmpty() ? collect() : HardwarePrice::query()
            ->visibleTo($organisationId)
            ->where('is_active', true)
            ->whereIn('item_name', $prices->pluck('item_name')->unique())
            ->selectRaw('item_name, unit, currency, MIN(price) as min_price, MAX(price) as max_price, COUNT(*) as offers')
            ->groupBy('item_name', 'unit', 'currency')
            ->get()
            ->keyBy(fn ($row) => mb_strtolower($row->item_name.'|'.$row->unit.'|'.$row->currency));

        $brands =
            (clone $baseQuery)
                ->where('is_active', true)
                ->whereNotNull('brand')
                ->where('brand', '!=', '')
                ->distinct()
                ->orderBy('brand')
                ->pluck('brand');

        $categories =
            (clone $baseQuery)
                ->where(
                    'is_active',
                    true
                )
                ->distinct()
                ->orderBy('category')
                ->pluck('category')
                ->filter()
                ->values();

        $suppliers =
            (clone $baseQuery)
                ->where(
                    'is_active',
                    true
                )
                ->distinct()
                ->orderBy('supplier')
                ->pluck('supplier')
                ->filter()
                ->values();

        $regions = HardwarePrice::regionsOf((clone $baseQuery)->where('is_active', true));

        $locations =
            (clone $baseQuery)
                ->where(
                    'is_active',
                    true
                )
                ->when(filled($this->region), fn ($q) => $q->where('region', $this->region))
                ->distinct()
                ->orderBy('location')
                ->pluck('location')
                ->filter()
                ->values();

        // Hardware + factory add up to "active"; total only counts what this user can see.
        $stats = [
            'total' =>
                (clone $baseQuery)
                    ->when(! $canManage, fn ($query) => $query->where('is_active', true))
                    ->count(),

            'active' =>
                (clone $baseQuery)
                    ->where(
                        'is_active',
                        true
                    )
                    ->count(),

            'hardware' =>
                (clone $baseQuery)
                    ->where('is_active', true)
                    ->where(
                        'price_type',
                        HardwarePrice::TYPE_HARDWARE
                    )
                    ->count(),

            'factory' =>
                (clone $baseQuery)
                    ->where('is_active', true)
                    ->where(
                        'price_type',
                        HardwarePrice::TYPE_FACTORY
                    )
                    ->count(),

            'categories' =>
                $categories->count(),

            'suppliers' =>
                $suppliers->count(),
        ];

        return view(
            'livewire.hardware-prices.index',
            [
                'prices' =>
                    $prices,

                'categories' =>
                    $categories,

                'suppliers' =>
                    $suppliers,

                'locations' =>
                    $locations,

                'regions' =>
                    $regions,

                'canManage' =>
                    $canManage,

                // Only members of an organisation can have prices of their own.
                'hasOwnPrices' =>
                    $organisationId !== null,

                'stats' =>
                    $stats,

                'categoryOptions' =>
                    $this->showForm
                        ? $this->categoryOptions($organisationId)
                        : [],

                'itemOptions' =>
                    $this->showForm
                        ? $this->itemOptions($organisationId, (string) ($this->form['category'] ?? ''))
                        : [],

                'brands' =>
                    $brands,

                'extremes' =>
                    $extremes,

                'bookmarkedIds' =>
                    $user->hardwareBookmarks()
                        ->whereIn('hardware_price_id', $prices->pluck('id'))
                        ->pluck('hardware_price_id')
                        ->all(),
            ]
        );
    }

    private function managementUser()
    {
        $user =
            auth()
                ->user()
                ?->fresh();

        abort_unless(
            $user
            && ($user->organisation_id || $user->isSuperAdmin())
            && $user->hasPermission(
                'hardware-prices.manage'
            ),
            403
        );

        return $user;
    }

    private function resetForm(): void
    {
        $this->editingId = null;

        $this->categoryChoice = '';

        $this->itemChoice = '';

        $this->form = [
            'item_name' => '',
            'brand' => '',
            'category' => '',
            'price_type' =>
                HardwarePrice::TYPE_HARDWARE,
            'specification' => '',
            'unit' => '',
            'price' => '',
            'currency' => \App\Support\Regional::currency(),
            'supplier' => '',
            'location' => '',
            'region' => '',
            'source_url' => '',
            'source_reference' => '',
            'material_code' => '',
            'valid_until' => '',
            'tax_inclusive' => '',
            'delivery_terms' => '',
            'fetched_at' =>
                now()->format(
                    'Y-m-d\TH:i'
                ),
            'is_active' => true,
        ];
    }
}
