<?php

namespace App\Livewire\Boqs;

use App\Models\Boq;
use App\Models\BoqItem;
use App\Models\BoqPricingBatch;
use App\Models\HardwarePrice;
use App\Services\BoqProcessingService;
use App\Services\PriceMatchingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use App\Livewire\Concerns\WithBulkSelection;

#[Layout('layouts.app')]
class Show extends Component
{
    use \App\Livewire\Concerns\ExportsTables;

    protected function exportViewData(): array
    {
        $user = auth()->user();
        $boq = $this->boq->fresh();
        abort_unless($boq && $this->canAccess($boq, $user->id, $user->organisation_id), 403);

        return $this->render()->getData();
    }
    use WithBulkSelection;
    use WithFileUploads;
    use WithPagination;

    /** File of estimated rates (one per item). */
    public $estimatesFile = null;

    /** Estimates read from the file, waiting for confirmation (item id => rate). */
    #[\Livewire\Attributes\Locked]
    public ?array $estimatePlan = null;

    /** Rows in the file that matched no BOQ item, shown in the preview. */
    #[\Livewire\Attributes\Locked]
    public array $estimateUnmatched = [];

    /** Location confirmed in the Generate BOQ popup (saved to the project). */
    public string $projectLocation = '';

    public bool $showGenerateModal = false;

    /** "Create revision": a copy of the BOQ with the next version, open for review. */
    public bool $showRevision = false;

    public string $revisionReason = '';

    /** Bulk rate adjustment: percentage applied to the selected items after a preview. */
    public bool $showBulkAdjust = false;

    public string $adjustPercent = '';

    /** Bulk rejection of the selected items asks for one reason. */
    public bool $showBulkReject = false;

    public string $bulkRejectionReason = '';

    public Boq $boq;

    public string $pdfUrl = '';

    public bool $showPdfPreview = false;

    public bool $showEmailShare = false;

    public string $shareEmail = '';

    public string $shareSubject = '';

    public string $shareMessage = '';

    /** @var array{parsed: int, matched: int, unmatched: int, location: string}|array{} */
    public array $generationSummary = [];

    public ?int $reviewingItemId = null;

    /** The reviewed item's updated_at when the review opened, to catch edits by someone else. */
    #[Locked]
    public ?string $reviewingItemVersion = null;

    /** "Request clarification" in the review dialog: the question for the BOQ owner. */
    public bool $showClarify = false;

    public string $clarifyReason = '';
    public ?int $rejectingItemId = null;
    public ?int $matchingItemId = null;

    public string $matchSearch = '';
    public array $automaticCandidates = [];
    public array $matchResults = [];

    public ?string $manualRate = null;
    public string $reviewNotes = '';
    public string $rejectionReason = '';

    public string $itemSearch = '';

    /** Item filter; bound to ?status= so the dashboard can link to an exact list. */
    #[Url(as: 'status', except: 'all')]
    public string $itemStatus = 'all';

    public const ITEM_STATUSES = ['all', 'matched', 'unmatched', 'unpriced', 'price-changed', 'pending', 'reviewed', 'approved', 'rejected'];

    /** "Update to current prices": confirmation dialog for moving stale items to their supplier's current price. */
    public bool $showPriceRefresh = false;
    public int $itemsPerPage = 25;

    public array $itemsPerPageOptions = [
        10,
        25,
        50,
        100,
    ];

    public function mount(Boq $boq): void
    {
        $user = auth()->user();

        abort_unless(
            $this->canAccess(
                $boq,
                $user->id,
                $user->organisation_id
            ),
            403
        );

        $this->boq = $boq;
        $this->refreshBoq();
        \App\Support\RecentItems::record($user, 'boq', $boq->id, (string) $boq->name, $boq->code);

        if (! in_array($this->itemStatus, self::ITEM_STATUSES, true)) {
            $this->itemStatus = 'all';
        }

        $this->pdfUrl = route(
            'boqs.pdf',
            $boq
        );
    }

    public function updatedItemSearch(): void
    {
        $this->resetPage('itemsPage');
    }

    public function updatedItemStatus(): void
    {
        if (! in_array($this->itemStatus, self::ITEM_STATUSES, true)) {
            $this->itemStatus = 'all';
        }

        $this->resetPage('itemsPage');
    }

    public function updatedItemsPerPage(): void
    {
        if (
            ! in_array(
                $this->itemsPerPage,
                $this->itemsPerPageOptions,
                true
            )
        ) {
            $this->itemsPerPage = 25;
        }

        $this->closeEditor();
        $this->resetPage('itemsPage');
    }

    public function clearItemFilters(): void
    {
        $this->itemSearch = '';
        $this->itemStatus = 'all';

        $this->closeEditor();
        $this->resetPage('itemsPage');
    }

    /** Saves the location typed on the BOQ page to the project. */
    public function saveProjectLocation(): bool
    {
        $boq = $this->authorisedBoq('boq.edit');
        $this->projectLocation = trim($this->projectLocation);

        $this->validate(['projectLocation' => ['required', 'string', 'max:255']], [], ['projectLocation' => __('project location')]);

        $boq->project()->update(['location' => $this->projectLocation]);
        $this->boq->refresh();
        $this->boq->load('project');
        $this->projectLocation = '';

        return true;
    }

    /** Generate BOQ opens a popup to confirm where the project is. */
    public function openGenerate(): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $this->projectLocation = $boq->pricingLocation(auth()->user());
        $this->resetValidation();
        $this->showGenerateModal = true;
    }

    /** @return list<string> places offered in the popup (project fields and recent projects). */
    private function locationSuggestions(): array
    {
        $user = auth()->user();
        $project = $this->boq->project;

        return collect([
            $project?->location,
            $project?->district,
            $project?->country,
            $user?->location,
            \App\Support\Regional::marketLocation(),
        ])
            ->merge(
                \App\Models\Project::query()
                    ->where(fn ($q) => $q->where('user_id', $user?->id)
                        ->when($user?->organisation_id, fn ($inner) => $inner->orWhere('organisation_id', $user->organisation_id)))
                    ->whereNotNull('location')
                    ->latest('updated_at')
                    ->limit(20)
                    ->pluck('location')
            )
            ->map(fn ($place) => trim((string) $place))
            ->filter()
            ->unique(fn ($place) => mb_strtolower($place))
            ->take(12)
            ->values()
            ->all();
    }

    public function closeGenerate(): void
    {
        $this->showGenerateModal = false;
        $this->resetValidation();
    }

    public function generateBoq(
        BoqProcessingService $processor
    ): void {
        $user = auth()->user()->fresh();

        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        // Prices are looked up for the location confirmed in the popup.
        $this->resetErrorBag('projectLocation');
        $this->projectLocation = trim($this->projectLocation);
        if ($this->projectLocation === '') {
            $this->addError('projectLocation', __('Enter the project location so prices can be looked up.'));

            return;
        }

        if ($this->projectLocation !== trim((string) $boq->project?->location)) {
            $boq->project()->update(['location' => mb_substr($this->projectLocation, 0, 255)]);
            $this->boq->refresh();
            $boq = $this->authorisedBoq('boq.edit');
        }

        $this->showGenerateModal = false;

        $gate = app(\App\Services\EntitlementGate::class);
        // Items already imported (e.g. a spreadsheet on upload) cost no further import.
        $needsExtraction = ! $boq->items()->exists();
        $allowance = $needsExtraction ? $gate->find($user, 'boq.import.excel', 'boq_imports') : null;

        if ($needsExtraction && ! $user->isSuperAdmin() && ! $allowance) {
            session()->flash('message', 'Your plan has no BOQ imports left. Upgrade or buy a top-up to generate this BOQ.');

            $this->redirectRoute('subscriptions.index');

            return;
        }

        $batch = $processor->start(
            $boq,
            $user->id,
            $user->organisation_id
        );

        if (
            $batch->status === 'completed'
            || $batch->status === 'completed_with_errors'
        ) {
            $this->generationSummary = [
                'parsed' => 0,

                'matched' =>
                    $batch->processed_items
                    - $batch->failed_items,

                'unmatched' =>
                    $batch->total_items
                    - (
                        $batch->processed_items
                        - $batch->failed_items
                    ),

                'location' =>
                    $batch->location,
            ];
        }

        if ($allowance && $batch->status !== 'failed') {
            $gate->consume($allowance, 'boq_imports');
        }

        $this->refreshBoq();
        $this->resetPage('itemsPage');
    }

    public function refreshProcessingStatus(): void
    {
        $this->runStalledGeneration();
        $this->refreshBoq();
    }

    /**
     * Safety net when no queue worker is running on the server: a Generate BOQ
     * batch still waiting after 45 seconds is processed by this page instead.
     */
    private function runStalledGeneration(): void
    {
        $batch = $this->processingBatch;

        if (! $batch) {
            return;
        }

        // Waiting with no worker to pick it up, or a chunk finished and nobody continued.
        $stalledQueued = $batch->status === 'queued' && $batch->created_at?->lt(now()->subSeconds(45));
        $stalledRunning = $batch->status === 'running' && $batch->updated_at?->lt(now()->subSeconds(15));

        if ($stalledQueued || $stalledRunning) {
            $this->runChunkNow($batch->id);
        }
    }

    /** Prices a short chunk of the batch in this request (well inside any time limit). */
    private function runChunkNow(int $batchId): void
    {
        set_time_limit(120);
        ignore_user_abort(true);

        try {
            \App\Jobs\ProcessBoqJob::dispatchSync($batchId, \App\Jobs\ProcessBoqJob::PAGE_BUDGET_SECONDS);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Admins: get prices for the selected items now (market prices first, then
     * the AI provider). Priced items are priced again; approved ones are kept.
     */
    public function priceSelected(BoqProcessingService $processor): void
    {
        $boq = $this->authorisedBoq('boq.edit');

        $ids = $boq->items()
            ->whereIn('id', array_map('intval', $this->selected))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'approved'))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($ids === []) {
            session()->flash('message', __('Select items that are not approved to get their prices.'));

            return;
        }

        $this->startPricing($processor, $boq, $ids);
    }

    /** Scan the price of one item that has no suggested price (or a new one). */
    public function scanItem(int $itemId, BoqProcessingService $processor): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $item = $boq->items()->whereKey($itemId)->firstOrFail();

        if ($item->status === 'approved') {
            session()->flash('message', __('Approved items keep their price.'));

            return;
        }

        $this->startPricing($processor, $boq, [$item->id]);
    }

    /** Scan prices for every item of this BOQ that has no suggested price. */
    public function scanUnpriced(BoqProcessingService $processor): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $ids = $this->unpricedQuery($boq->items())->orderBy('id')->pluck('id')->all();

        if ($ids === []) {
            session()->flash('message', __('Every item already has a suggested price.'));

            return;
        }

        $this->startPricing($processor, $boq, $ids);
    }

    /** Items without a suggested price that can still be priced (not approved). */
    private function unpricedQuery($query)
    {
        return $query->needsPrice();
    }

    /** @param  list<int>  $ids */
    private function startPricing(BoqProcessingService $processor, Boq $boq, array $ids): void
    {
        $user = auth()->user()->fresh();

        if ($this->isProcessing) {
            session()->flash('message', __('Prices are already being fetched for this BOQ. Wait for it to finish, then scan again.'));

            return;
        }

        if ($boq->pricingLocation($user) === '') {
            $this->openGenerate();
            $this->addError('projectLocation', __('Enter the project location so prices can be looked up.'));

            return;
        }

        $batch = $processor->start($boq, $user->id, $user->organisation_id, $ids);

        if ($batch->status === 'queued' || $batch->status === 'running') {
            $this->runChunkNow($batch->id);
        }

        $this->clearSelection();
        $this->refreshBoq();
        session()->flash('status', trans_choice('Getting prices for :count item. You can keep working; the list updates as prices arrive.|Getting prices for :count items. You can keep working; the list updates as prices arrive.', count($ids), ['count' => count($ids)]));
    }

    public function getProcessingBatchProperty(): ?BoqPricingBatch
    {
        return BoqPricingBatch::query()
            ->where(
                'boq_id',
                $this->boq->getKey()
            )
            ->latest()
            ->first();
    }

    public function getIsProcessingProperty(): bool
    {
        $batch = $this->processingBatch;

        return $batch
            && in_array(
                $batch->status,
                [
                    'queued',
                    'running',
                ],
                true
            );
    }

    public function startReview(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $item = $this->itemForBoq(
            $boq,
            $itemId
        );

        abort_if(
            $item->status === 'approved',
            422,
            'Approved items cannot be reviewed again.'
        );

        $this->reviewingItemId =
            $item->id;

        $this->reviewingItemVersion = $item->updated_at?->toIso8601String();
        $this->showClarify = false;
        $this->clarifyReason = '';

        $this->rejectingItemId =
            null;

        $this->matchingItemId =
            null;

        $this->manualRate =
            $item->reviewed_rate
            ?? $item->ai_suggested_rate;

        $this->reviewNotes =
            $item->notes
            ?? '';

        $this->resetValidation();
    }

    public function startMatching(
        int $itemId,
        PriceMatchingService $matcher
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $item = $this
            ->itemForBoq(
                $boq,
                $itemId
            )
            ->load(
                'boq.project'
            );

        abort_if(
            $item->status === 'approved',
            422,
            'Approved items cannot be rematched.'
        );

        $location =
            $this->projectLocation(
                $boq
            );

        $this->matchingItemId =
            $item->id;

        $this->reviewingItemId =
            null;

        $this->rejectingItemId =
            null;

        $this->matchSearch =
            '';

        $this->automaticCandidates =
            $matcher
                ->findMatches(
                    $item,
                    5,
                    $location
                )
                ->map(
                    fn (array $match) =>
                        $this->candidateData(
                            $match['hardware_price'],
                            (int) round(
                                $match['similarity_score']
                                * 100
                            )
                        )
                )
                ->all();

        $this->matchResults =
            $matcher
                ->searchForManualMatch(
                    $item,
                    '',
                    12,
                    $location
                )
                ->map(
                    fn (HardwarePrice $price) =>
                        $this->candidateData(
                            $price
                        )
                )
                ->all();

        $this->resetValidation();
    }

    public function updatedMatchSearch(): void
    {
        if (
            $this->matchingItemId === null
        ) {
            return;
        }

        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $item = $this
            ->itemForBoq(
                $boq,
                $this->matchingItemId
            )
            ->load(
                'boq.project'
            );

        $this->matchSearch =
            mb_substr(
                $this->matchSearch,
                0,
                100
            );

        $this->matchResults =
            app(
                PriceMatchingService::class
            )
                ->searchForManualMatch(
                    $item,
                    $this->matchSearch,
                    12,
                    $this->projectLocation(
                        $boq
                    )
                )
                ->map(
                    fn (HardwarePrice $price) =>
                        $this->candidateData(
                            $price
                        )
                )
                ->all();
    }

    public function selectHardwarePrice(
        int $itemId,
        int $priceId,
        PriceMatchingService $matcher
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $userId = (int) auth()->id();

        DB::transaction(
            function () use (
                $boq,
                $itemId,
                $priceId,
                $matcher,
                $userId
            ): void {
                $item = $this
                    ->lockedItemForBoq(
                        $boq,
                        $itemId
                    )
                    ->load(
                        'boq.project'
                    );

                abort_if(
                    $item->status === 'approved',
                    422,
                    'Approved items cannot be rematched.'
                );

                $price =
                    HardwarePrice::query()
                        ->findOrFail(
                            $priceId
                        );

                $matcher
                    ->applyManualPrice(
                        $item,
                        $price,
                        $userId
                    );

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->closeEditor();
        $this->refreshBoq();
    }

    public function reviewUsingSuggested(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        DB::transaction(
            function () use (
                $boq,
                $itemId
            ): void {
                $item =
                    $this->lockedItemForBoq(
                        $boq,
                        $itemId
                    );

                abort_if(
                    $item->status === 'approved',
                    422,
                    'Approved items cannot be reviewed again.'
                );
                $this->assertUnchangedSinceOpened($item);

                // A suggested rate of 0 means no price was found (see BoqItem::scopeNeedsPrice).
                if (
                    $item->ai_suggested_rate === null
                    || (float) $item->ai_suggested_rate <= 0
                ) {
                    throw ValidationException::withMessages([
                        'review' =>
                            'This item does not have a suggested rate to review.',
                    ]);
                }

                $this->markReviewed(
                    $item,
                    (float) $item->ai_suggested_rate,
                    trim(
                        $this->reviewNotes
                    )
                );

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->closeEditor();
        $this->refreshBoq();
    }

    public function reviewItem(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $validated =
            $this->validate([
                'manualRate' => [
                    'required',
                    'numeric',
                    'min:0',
                    'max:9999999999999.99',
                ],

                'reviewNotes' => [
                    'nullable',
                    'string',
                    'max:2000',
                ],
            ]);

        // A manual override stays visible with its reason: required when the rate
        // differs from the suggestion, and for a nil (0) rate.
        $suggested = $boq->items()->whereKey($itemId)->value('ai_suggested_rate');
        $isOverride = (float) $validated['manualRate'] <= 0
            || $suggested === null
            || abs((float) $suggested - (float) $validated['manualRate']) >= 0.005;
        if ($isOverride && trim((string) ($validated['reviewNotes'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'reviewNotes' => __('Give a reason for a rate that differs from the suggested price.'),
            ]);
        }

        DB::transaction(
            function () use (
                $boq,
                $itemId,
                $validated
            ): void {
                $item =
                    $this->lockedItemForBoq(
                        $boq,
                        $itemId
                    );

                abort_if(
                    $item->status === 'approved',
                    422,
                    'Approved items cannot be reviewed again.'
                );
                $this->assertUnchangedSinceOpened($item);

                $this->markReviewed(
                    $item,
                    (float) $validated[
                        'manualRate'
                    ],
                    trim(
                        $validated[
                            'reviewNotes'
                        ]
                        ?? ''
                    )
                );

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->closeEditor();
        $this->refreshBoq();
    }

    public function approveItem(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.approve'
        );

        DB::transaction(
            function () use (
                $boq,
                $itemId
            ): void {
                $item =
                    $this->lockedItemForBoq(
                        $boq,
                        $itemId
                    );

                $this->markApproved(
                    $item
                );

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->refreshBoq();
    }

    public function startReject(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $item =
            $this->itemForBoq(
                $boq,
                $itemId
            );

        abort_if(
            $item->status === 'approved',
            422,
            'Approved items cannot be rejected.'
        );

        $this->rejectingItemId =
            $item->id;

        $this->reviewingItemId =
            null;

        $this->matchingItemId =
            null;

        $this->rejectionReason =
            '';

        $this->resetValidation();
    }

    public function rejectItem(
        int $itemId
    ): void {
        $boq = $this->authorisedBoq(
            'boq.edit'
        );

        $validated =
            $this->validate([
                'rejectionReason' => [
                    'required',
                    'string',
                    'max:2000',
                ],
            ]);

        DB::transaction(
            function () use (
                $boq,
                $itemId,
                $validated
            ): void {
                $item =
                    $this->lockedItemForBoq(
                        $boq,
                        $itemId
                    );

                abort_if(
                    $item->status === 'approved',
                    422,
                    'Approved items cannot be rejected.'
                );

                $item->update([
                    'approved_rate' => null,
                    'approved_by' => null,
                    'approved_at' => null,

                    'status' =>
                        'rejected',

                    'rejected_by' =>
                        auth()->id(),

                    'rejected_at' =>
                        now(),

                    'rejection_reason' =>
                        trim(
                            $validated[
                                'rejectionReason'
                            ]
                        ),
                ]);

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->closeEditor();
        $this->refreshBoq();
    }

    private function finishBulk(string $message): void
    {
        $this->clearSelection();
        $this->closeEditor();
        $this->refreshBoq();
        session()->flash('status', $message);
    }

    /** Selected items: accept the suggested price as the reviewed price. */
    public function bulkAcceptSuggested(\App\Services\BoqItemReview $review): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $result = $review->acceptSuggested($boq, array_map('intval', $this->selected), (int) auth()->id());

        $this->finishBulk(__(':done suggested price(s) accepted as reviewed.', ['done' => $result['done']])
            .($result['skipped'] ? ' '.__(':count skipped (approved or without a suggested price).', ['count' => $result['skipped']]) : ''));
    }

    /** Selected items: approve them (a suggested price is accepted first when needed). */
    public function bulkApprove(\App\Services\BoqItemReview $review): void
    {
        $boq = $this->authorisedBoq('boq.approve');
        $result = $review->approve($boq, array_map('intval', $this->selected), (int) auth()->id());

        $this->finishBulk(__(':done item(s) approved.', ['done' => $result['done']])
            .($result['skipped'] ? ' '.__(':count skipped (already approved or without a price).', ['count' => $result['skipped']]) : ''));
    }

    /** Columns that can be edited directly in the items table. */
    public const INLINE_FIELDS = ['item_code', 'description', 'unit', 'quantity', 'reviewed_rate'];

    /**
     * Save one cell edited in the items table. Returns the outcome to the browser
     * instead of failing the request, so the cell can show the message in place:
     *   ['ok' => true]                    saved
     *   ['ok' => false, 'message' => ...] not saved (invalid, approved, or changed by someone else)
     *   ['ok' => false, 'review' => true] a rate that differs from the suggestion: the review
     *                                     dialog opens with it, to ask for the reason
     *
     * @param  ?string  $version  the row's updated_at when it was shown, to catch edits by someone else
     * @return array{ok: bool, message?: string, review?: bool}
     */
    public function saveInline(int $itemId, string $field, mixed $value, ?string $version = null): array
    {
        abort_unless(in_array($field, self::INLINE_FIELDS, true), 422);
        $boq = $this->authorisedBoq('boq.edit');

        $value = is_string($value) ? trim($value) : $value;
        if (in_array($field, ['quantity', 'reviewed_rate'], true) && is_string($value)) {
            // Accept what people type: "1,250.50" or "1 250,5" style separators.
            $value = self::parseNumber($value);
        }

        $validator = \Illuminate\Support\Facades\Validator::make(['value' => $value], ['value' => match ($field) {
            'item_code' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'unit' => ['nullable', 'string', 'max:50'],
            'quantity' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'reviewed_rate' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
        }], [], ['value' => match ($field) {
            'item_code' => __('item code'), 'description' => __('description'), 'unit' => __('unit'),
            'quantity' => __('quantity'), 'reviewed_rate' => __('rate'),
        }]);
        if ($validator->fails()) {
            return ['ok' => false, 'message' => $validator->errors()->first('value')];
        }

        $result = DB::transaction(function () use ($boq, $itemId, $field, $value, $version): array {
            $item = $this->lockedItemForBoq($boq, $itemId);

            if ($item->status === 'approved') {
                return ['ok' => false, 'message' => __('Approved items are locked. Create a revision to change them.')];
            }
            if ($version !== null && $version !== '' && $item->updated_at?->toIso8601String() !== $version) {
                return ['ok' => false, 'message' => __('Someone else changed this item. The latest values are now shown; try again.')];
            }

            if ($field === 'reviewed_rate') {
                $suggested = $item->ai_suggested_rate;
                $matchesSuggestion = $suggested !== null && (float) $suggested > 0 && (float) $value > 0
                    && abs((float) $suggested - (float) $value) < 0.005;
                if (! $matchesSuggestion) {
                    return ['ok' => false, 'review' => true];
                }

                $this->markReviewed($item, (float) $value, (string) ($item->notes ?? ''));
                $this->syncBoqStatus($boq);

                return ['ok' => true];
            }

            $previous = $item->{$field};
            $changes = [$field => $value === '' ? null : $value];

            // An unpriced row's amount follows its own quantity × original rate (lump sums untouched).
            if ($field === 'quantity' && $item->approved_rate === null && $item->original_rate !== null
                && abs((float) $item->amount - round((float) $item->quantity * (float) $item->original_rate, 2)) < 0.01) {
                $changes['amount'] = round((float) $value * (float) $item->original_rate, 2);
            }

            $item->update($changes);

            \App\Support\Activity::record('boq_item.edited', $item, \App\Support\Activity::boqRef($boq->id),
                [$field => $previous], [$field => $item->{$field}]);

            return ['ok' => true];
        });

        if (! empty($result['review'])) {
            // Same rules as the review dialog: a rate other than the suggestion needs a reason.
            $this->startReview($itemId);
            $this->manualRate = (string) $value;
            $this->addError('reviewNotes', __('Give a reason for a rate that differs from the suggested price.'));
        }

        return $result;
    }

    /**
     * A typed number as a plain number string, read with the user's number format
     * (Profile > Display): "1,250.50" or, for comma-decimal formats, "1.250,50" / "1 250,5".
     * Anything unreadable is returned unchanged for validation to reject.
     */
    private static function parseNumber(string $value): string
    {
        $format = (string) (auth()->user()?->displayPreferences()['number_format'] ?? '1,234.56');
        $commaDecimal = in_array($format, ['1.234,56', '1 234,56'], true);

        $clean = str_replace([' ', "\u{00A0}", "\u{202F}", "'"], '', $value);
        $clean = $commaDecimal
            ? str_replace(['.', ','], ['', '.'], $clean)
            : str_replace(',', '', $clean);

        return is_numeric($clean) ? $clean : $value;
    }

    public function openPriceRefresh(): void
    {
        $this->authorisedBoq('boq.edit');
        $this->showPriceRefresh = true;
    }

    public function closePriceRefresh(): void
    {
        $this->showPriceRefresh = false;
    }

    /**
     * Move every item still on an old supplier price to that supplier's current
     * price. Updated items go back to "pending" so the new rate is reviewed.
     */
    public function refreshLinkedPrices(\App\Services\PriceImpact $impact, PriceMatchingService $matcher): void
    {
        $boq = $this->authorisedBoq('boq.edit');

        $updated = $impact->refresh($boq, (int) auth()->id(), $matcher);
        if ($updated > 0) {
            $this->syncBoqStatus($boq);
        }

        $this->showPriceRefresh = false;
        $this->itemStatus = $updated > 0 ? 'pending' : $this->itemStatus;
        $this->resetPage('itemsPage');
        $this->refreshBoq();

        session()->flash('status', trans_choice(
            ':count item now uses the current supplier price and is waiting for review.|:count items now use the current supplier price and are waiting for review.',
            $updated, ['count' => $updated]));
    }

    public function openRevision(): void
    {
        $this->authorisedBoq('boq.edit');
        abort_unless(auth()->user()->can('update', $this->boq), 403);
        $this->revisionReason = '';
        $this->resetValidation();
        $this->showRevision = true;
    }

    /** Copy this BOQ into a new version; the original stays exactly as approved. */
    public function createRevision(\App\Services\BoqRevisionService $revisions): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        abort_unless(auth()->user()->can('update', $boq), 403);
        $reason = trim($this->validate(['revisionReason' => ['required', 'string', 'min:3', 'max:1000']], [], ['revisionReason' => __('reason')])['revisionReason']);

        try {
            $revision = $revisions->create($boq, auth()->user(), $reason);
        } catch (ValidationException $e) {
            $this->addError('revisionReason', collect($e->errors())->flatten()->first());

            return;
        }

        $this->showRevision = false;
        session()->flash('status', __('Version :version created. Approved rates were copied as reviewed rates and need approval again.', ['version' => $revision->version]));
        $this->redirectRoute('boqs.show', $revision);
    }

    public function openBulkAdjust(): void
    {
        $this->authorisedBoq('boq.edit');
        $this->adjustPercent = '';
        $this->resetValidation();
        $this->showBulkAdjust = $this->selected !== [];
    }

    /** Selected items: set the reviewed rate to the current rate adjusted by a percentage. */
    public function bulkAdjust(\App\Services\BoqItemReview $review): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $percent = (float) $this->validate([
            'adjustPercent' => ['required', 'numeric', 'between:-90,500', 'not_in:0'],
        ], [], ['adjustPercent' => __('percentage')])['adjustPercent'];

        $started = microtime(true);
        $result = $review->adjust($boq, array_map('intval', $this->selected), $percent, (int) auth()->id());
        \App\Support\Activity::record('bulk.completed', $boq, \App\Support\Activity::boqRef($boq->id), null, [
            'kind' => 'rate_adjustment', 'rows' => $result['done'], 'skipped' => $result['skipped'], 'percent' => $percent,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ], $boq->organisation_id);

        $this->showBulkAdjust = false;
        $this->finishBulk(__(':done rate(s) adjusted and marked reviewed.', ['done' => $result['done']])
            .($result['skipped'] ? ' '.__(':count skipped (approved or without a rate).', ['count' => $result['skipped']]) : ''));
    }

    public function openBulkReject(): void
    {
        $this->authorisedBoq('boq.edit');
        $this->bulkRejectionReason = '';
        $this->resetValidation();
        $this->showBulkReject = $this->selected !== [];
    }

    /** Selected items: reject the price with one reason. */
    public function bulkReject(\App\Services\BoqItemReview $review): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $reason = trim($this->validate([
            'bulkRejectionReason' => ['required', 'string', 'max:2000'],
        ], [], ['bulkRejectionReason' => __('reason')])['bulkRejectionReason']);

        $result = $review->reject($boq, array_map('intval', $this->selected), $reason, (int) auth()->id());

        $this->showBulkReject = false;
        $this->finishBulk(__(':done item(s) rejected.', ['done' => $result['done']])
            .($result['skipped'] ? ' '.__(':count approved item(s) kept.', ['count' => $result['skipped']]) : ''));
    }

    public function approveAllReviewed(): void
    {
        $boq = $this->authorisedBoq(
            'boq.approve'
        );

        DB::transaction(
            function () use ($boq): void {
                $items =
                    $boq
                        ->items()
                        ->where(
                            'status',
                            'reviewed'
                        )
                        ->lockForUpdate()
                        ->get();

                foreach (
                    $items
                    as $item
                ) {
                    $this->markApproved(
                        $item
                    );
                }

                $this->syncBoqStatus(
                    $boq
                );
            }
        );

        $this->refreshBoq();
    }

    public function closeEditor(): void
    {
        $this->reviewingItemId =
            null;

        $this->rejectingItemId =
            null;

        $this->matchingItemId =
            null;

        $this->matchSearch =
            '';

        $this->automaticCandidates =
            [];

        $this->matchResults =
            [];

        $this->manualRate =
            null;

        $this->reviewNotes =
            '';

        $this->rejectionReason =
            '';

        $this->resetValidation();
    }

    private function canAccess(
        Boq $boq,
        int $userId,
        ?int $organisationId
    ): bool {
        if (
            $organisationId !== null
        ) {
            return
                $boq->organisation_id
                    === $organisationId

                && $boq
                    ->project
                    ->organisation_id
                    === $organisationId;
        }

        return
            $boq->organisation_id
                === null

            && $boq
                ->project
                ->organisation_id
                === null

            && $boq
                ->project
                ->user_id
                === $userId;
    }

    public function openPdfPreview(): void
    {
        $this->showPdfPreview = true;
    }

    public function closePdfPreview(): void
    {
        $this->showPdfPreview = false;
    }

    public function openEmailShare(): void
    {
        $this->shareEmail = '';
        $this->shareSubject = app(\App\Services\BoqShareService::class)->defaultSubject($this->boq);
        $this->shareMessage = '';
        $this->resetValidation();
        $this->showEmailShare = true;
    }

    public function closeEmailShare(): void
    {
        $this->showEmailShare = false;
    }

    public function sendShareEmail(\App\Services\BoqShareService $shares): void
    {
        $user = auth()->user();
        abort_unless($user->can('view', $this->boq), 403);

        $data = $this->validate([
            'shareEmail' => ['required', 'email', 'max:255'],
            'shareSubject' => ['required', 'string', 'max:200'],
            'shareMessage' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $shares->email($this->boq, $user, $data['shareEmail'], $data['shareSubject'], $data['shareMessage'] ?: null);
        } catch (\Throwable $e) {
            report($e);
            $this->addError('shareEmail', __('The email could not be sent. Please try again later.'));

            return;
        }

        $this->showEmailShare = false;
        session()->flash('status', __('BOQ sent to :email.', ['email' => $data['shareEmail']]));
    }

    /**
     * Soft-delete this BOQ (owner or same organisation, with boq.edit) and return to the list.
     */
    public function deleteBoq(): void
    {
        $boq = Boq::with('project')->findOrFail($this->boq->id);

        abort_unless(auth()->user()->can('delete', $boq), 403);

        $boq->delete();

        session()->flash('status', __('BOQ deleted.'));
        $this->redirectRoute('boqs.index');
    }

    private function authorisedBoq(
        string $permission
    ): Boq {
        $user =
            auth()
                ->user()
                ?->fresh();

        abort_unless(
            $user
            && $user->hasPermission(
                $permission
            ),
            403
        );

        $boq =
            Boq::query()
                ->with(
                    'project'
                )
                ->findOrFail(
                    $this
                        ->boq
                        ->getKey()
                );

        abort_unless(
            $this->canAccess(
                $boq,
                $user->id,
                $user->organisation_id
            ),
            403
        );

        return $boq;
    }

    private function itemForBoq(
        Boq $boq,
        int $itemId
    ): BoqItem {
        return
            $boq
                ->items()
                ->findOrFail(
                    $itemId
                );
    }

    private function lockedItemForBoq(
        Boq $boq,
        int $itemId
    ): BoqItem {
        return
            $boq
                ->items()
                ->lockForUpdate()
                ->findOrFail(
                    $itemId
                );
    }

    /** Refuse to overwrite a review someone else saved after this dialog opened. */
    private function assertUnchangedSinceOpened(BoqItem $item): void
    {
        if ($this->reviewingItemId === $item->id && $this->reviewingItemVersion !== null
            && $item->updated_at?->toIso8601String() !== $this->reviewingItemVersion) {
            throw ValidationException::withMessages([
                'manualRate' => __('Someone else changed this item while you were reviewing it. Close and reopen it to see the latest rate.'),
            ]);
        }
    }

    /**
     * Ask the BOQ owner about an item's rate instead of accepting or rejecting it:
     * creates a follow-up on the project (assigned to the BOQ owner) and records it.
     */
    public function requestClarification(int $itemId, \App\Services\NotificationDispatcher $dispatcher): void
    {
        $boq = $this->authorisedBoq('boq.edit');
        $item = $this->itemForBoq($boq, $itemId);
        $reason = trim($this->validate(['clarifyReason' => ['required', 'string', 'min:3', 'max:2000']], [], ['clarifyReason' => __('question')])['clarifyReason']);

        $user = auth()->user();
        $boq->loadMissing('project');
        $assignee = $boq->owner_id ?? $boq->project?->user_id ?? $user->id;
        if ($boq->project && ! $boq->project->isAccessibleTo(\App\Models\User::find($assignee) ?? $user)) {
            $assignee = $user->id;
        }

        $followUp = \App\Models\FollowUp::create([
            'organisation_id' => $boq->project?->organisation_id,
            'project_id' => $boq->project_id,
            'boq_id' => $boq->id,
            'title' => \Illuminate\Support\Str::limit(__('Clarify rate: :item', ['item' => $item->item_code ?: $item->description]), 250),
            'notes' => $reason,
            'assigned_to' => $assignee,
            'created_by' => $user->id,
            'due_date' => now()->addDays(3)->toDateString(),
            'status' => \App\Models\FollowUp::OPEN,
        ]);

        \App\Support\Activity::record('boq_item.clarification_requested', $item, \App\Support\Activity::boqRef($boq->id), null, ['question' => $reason, 'follow_up_id' => $followUp->id]);

        if ($assignee !== $user->id && ($recipient = \App\Models\User::find($assignee))) {
            $dispatcher->notify(
                user: $recipient,
                category: 'approvals',
                type: 'boq',
                title: __('Rate clarification requested'),
                message: __(':name asked about ":item" on :boq: :question', ['name' => $user->name, 'item' => \Illuminate\Support\Str::limit((string) $item->description, 80), 'boq' => $boq->name, 'question' => $reason]),
                data: ['boq_id' => $boq->id, 'boq_item_id' => $item->id, 'follow_up_id' => $followUp->id],
                url: route('boqs.show', $boq),
                dedupeKey: "boq-clarify-{$followUp->id}",
            );
        }

        $this->closeEditor();
        session()->flash('status', __('Clarification requested. A follow-up was added to the project.'));
    }

    private function markReviewed(
        BoqItem $item,
        float $rate,
        string $notes
    ): void {
        $item->update([
            'reviewed_rate' =>
                $rate,

            'reviewed_by' =>
                auth()->id(),

            'reviewed_at' =>
                now(),

            'approved_rate' =>
                null,

            'approved_by' =>
                null,

            'approved_at' =>
                null,

            'rejected_by' =>
                null,

            'rejected_at' =>
                null,

            'rejection_reason' =>
                null,

            'notes' =>
                $notes !== ''
                    ? $notes
                    : null,

            'status' =>
                'reviewed',
        ]);
    }

    private function projectLocation(
        Boq $boq
    ): string {
        return trim(
            (string) (
                $boq
                    ->project
                    ->location

                ?: $boq
                    ->project
                    ->district

                ?: $boq
                    ->project
                    ->country
            )
        );
    }

    private function candidateData(
        HardwarePrice $price,
        ?int $similarity = null
    ): array {
        return [
            'id' =>
                $price->id,

            'item_name' =>
                $price->item_name,

            'brand' =>
                $price->brand,

            'specification' =>
                $price->specification,

            'category' =>
                $price->category,

            'unit' =>
                $price->unit,

            'supplier' =>
                $price->supplier,

            'location' =>
                $price->location,

            'fetched_at' =>
                $price
                    ->fetched_at
                    ?->format(
                        'M j, Y'
                    ),

            'price' =>
                $price->price,

            'currency' =>
                $price->currency,

            'similarity' =>
                $similarity,
        ];
    }

    private function markApproved(
        BoqItem $item
    ): void {
        if (
            $item->status !== 'reviewed'
            || $item->reviewed_rate === null
        ) {
            throw ValidationException::withMessages([
                'approval' =>
                    'Only reviewed items can be approved.',
            ]);
        }

        $item->fill([
            'approved_rate' =>
                $item->reviewed_rate,

            'approved_by' =>
                auth()->id(),

            'approved_at' =>
                now(),

            'rejected_by' =>
                null,

            'rejected_at' =>
                null,

            'rejection_reason' =>
                null,

            'status' =>
                'approved',
        ]);

        $item->recalculateAmount();

        $item->save();
    }

    private function syncBoqStatus(
        Boq $boq
    ): void {
        $hasItems =
            $boq
                ->items()
                ->exists();

        $allApproved =
            $hasItems

            && ! $boq
                ->items()
                ->where(
                    'status',
                    '!=',
                    'approved'
                )
                ->exists();

        $boq->update([
            'status' =>
                $allApproved
                    ? 'approved'
                    : 'under_review',
        ]);
    }

    /** Location prices changed (priced for another place, or switched). */
    #[\Livewire\Attributes\On('boq-prices-updated')]
    public function onPricesUpdated(): void
    {
        $this->refreshBoq();
    }

    private function refreshBoq(): void
    {
        /*
         * Do not eager-load all BOQ items here.
         *
         * A large uploaded BOQ may contain hundreds or thousands
         * of rows. Items are loaded through the paginator in render().
         */
        $this->boq =
            $this
                ->boq
                ->fresh([
                    'project',
                ]);
    }

    public function uploadEstimates(\App\Services\BoqEstimateImporter $importer): void
    {
        abort_unless(auth()->user()?->can('update', $this->boq), 403);

        $this->validate(['estimatesFile' => \App\Services\BoqUploadNormalizer::rules()], [], ['estimatesFile' => __('estimated prices file')]);

        try {
            $plan = $importer->read($this->boq, $this->estimatesFile);
        } catch (ValidationException $e) {
            $this->addError('estimatesFile', collect($e->errors())->flatten()->first());

            return;
        }

        // Nothing is saved yet: the preview lists what will change.
        $this->reset('estimatesFile');
        $this->estimatePlan = $plan['rates'];
        $this->estimateUnmatched = $plan['unmatched'];
    }

    public function confirmEstimates(\App\Services\BoqEstimateImporter $importer): void
    {
        abort_unless(auth()->user()?->can('update', $this->boq), 403);
        if ($this->estimatePlan === null) {
            return;
        }

        $started = microtime(true);
        $result = $importer->apply($this->boq, $this->estimatePlan);
        \App\Support\Activity::record('boq.estimates_imported', $this->boq, \App\Support\Activity::boqRef($this->boq->id), null, [
            'kind' => 'estimates', 'updated' => $result['updated'], 'locked' => $result['locked'],
            'rows' => count($this->estimatePlan), 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ], $this->boq->organisation_id);
        $unmatched = count($this->estimateUnmatched);
        $this->cancelEstimates();

        $message = trans_choice(':count estimated price updated.|:count estimated prices updated.', $result['updated'], ['count' => $result['updated']]);
        if ($result['locked'] > 0) {
            $message .= ' '.trans_choice(':count approved item was left unchanged.|:count approved items were left unchanged.', $result['locked'], ['count' => $result['locked']]);
        }
        if ($unmatched > 0) {
            $message .= ' '.__(':count row(s) did not match a BOQ item.', ['count' => $unmatched]);
        }
        session()->flash('status', $message);
        $this->boq->refresh();
    }

    public function cancelEstimates(): void
    {
        $this->estimatePlan = null;
        $this->estimateUnmatched = [];
    }

    /**
     * Effect of the rate being typed on the line and the BOQ total, using the same
     * rule as BoqTotals (approved, else reviewed, else suggested rate).
     *
     * @return array{current_rate: ?float, new_rate: ?float, line_current: float, line_new: ?float, boq_current: float, boq_new: ?float}
     */
    private function reviewImpact(BoqItem $item): array
    {
        $quantity = (float) $item->quantity;
        $current = $item->approved_rate ?? $item->reviewed_rate ?? $item->ai_suggested_rate;
        $current = $current !== null ? (float) $current : null;
        $new = is_numeric($this->manualRate) ? (float) $this->manualRate : null;

        $lineCurrent = round($quantity * ($current ?? 0), 2);
        $lineNew = $new !== null ? round($quantity * $new, 2) : null;
        $boqCurrent = (float) app(\App\Services\BoqTotals::class)->forBoq($this->boq)['generated_total'];

        return [
            'current_rate' => $current,
            'new_rate' => $new,
            'line_current' => $lineCurrent,
            'line_new' => $lineNew,
            'boq_current' => $boqCurrent,
            'boq_new' => $lineNew !== null ? round($boqCurrent - $lineCurrent + $lineNew, 2) : null,
        ];
    }

    public function render()
    {
        $itemsQuery =
            $this
                ->boq
                ->items()
                ->with([
                    'hardwarePrice',
                    'matchedBy',
                    'reviewedBy',
                    'approvedBy',
                    'rejectedBy',
                ])

                ->when(
                    trim(
                        $this->itemSearch
                    ) !== '',
                    function (
                        $query
                    ): void {
                        $term =
                            '%'
                            .trim(
                                $this->itemSearch
                            )
                            .'%';

                        $query->where(
                            function (
                                $inner
                            ) use ($term): void {
                                $inner
                                    ->where(
                                        'description',
                                        'like',
                                        $term
                                    )
                                    ->orWhere(
                                        'item_code',
                                        'like',
                                        $term
                                    )
                                    ->orWhere(
                                        'unit',
                                        'like',
                                        $term
                                    );
                            }
                        );
                    }
                )

                ->when(
                    $this->itemStatus
                        === 'matched',
                    fn ($query) =>
                        $query->whereNotNull(
                            'hardware_price_id'
                        )
                )

                ->when(
                    $this->itemStatus
                        === 'unmatched',
                    fn ($query) => $query->needsMatch()
                )

                ->when(
                    $this->itemStatus === 'unpriced',
                    fn ($query) => $this->unpricedQuery($query)
                )

                ->when(
                    $this->itemStatus === 'price-changed',
                    fn ($query) => $query->whereIn('id', app(\App\Services\PriceImpact::class)->staleItems($this->boq)->select('boq_items.id'))
                )

                ->when(
                    in_array(
                        $this->itemStatus,
                        [
                            'pending',
                            'reviewed',
                            'approved',
                            'rejected',
                        ],
                        true
                    ),
                    fn ($query) =>
                        $query->where(
                            'status',
                            $this->itemStatus
                        )
                )

                ->orderBy(
                    'id'
                );

        $items =
            $itemsQuery->paginate(
                $this->exportPageSize($this->itemsPerPage),
                ['*'],
                'itemsPage'
            );

        // Keep an open review independent of the currently visible page/filter.
        $reviewModalItem = $this->reviewingItemId
            ? $this->boq->items()->with(['hardwarePrice', 'matchedBy', 'reviewedBy', 'approvedBy', 'rejectedBy'])->find($this->reviewingItemId)
            : null;

        /*
         * One aggregate query replaces several separate count
         * queries and avoids loading all items into memory.
         */
        $stats =
            $this
                ->boq
                ->items()
                ->selectRaw(
                    'COUNT(*) as total'
                )
                ->selectRaw(
                    'SUM(CASE WHEN hardware_price_id IS NOT NULL THEN 1 ELSE 0 END) as matched'
                )
                ->selectRaw(
                    "SUM(CASE WHEN hardware_price_id IS NULL AND (status IS NULL OR status != 'approved') THEN 1 ELSE 0 END) as unmatched"
                )
                ->selectRaw(
                    "SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending"
                )
                ->selectRaw(
                    "SUM(CASE WHEN status = 'reviewed' THEN 1 ELSE 0 END) as reviewed"
                )
                ->selectRaw(
                    "SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved"
                )
                ->selectRaw(
                    "SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected"
                )
                ->selectRaw(
                    "SUM(CASE WHEN (ai_suggested_rate IS NULL OR ai_suggested_rate <= 0) AND (status IS NULL OR status != 'approved') THEN 1 ELSE 0 END) as unpriced"
                )
                ->first();

        $itemStats = [
            'total' =>
                (int) (
                    $stats->total
                    ?? 0
                ),

            'matched' =>
                (int) (
                    $stats->matched
                    ?? 0
                ),

            'unmatched' => (int) ($stats->unmatched ?? 0),

            'pending' =>
                (int) (
                    $stats->pending
                    ?? 0
                ),

            'reviewed' =>
                (int) (
                    $stats->reviewed
                    ?? 0
                ),

            'approved' =>
                (int) (
                    $stats->approved
                    ?? 0
                ),

            'rejected' =>
                (int) (
                    $stats->rejected
                    ?? 0
                ),

            'unpriced' => (int) ($stats->unpriced ?? 0),
        ];

        return view(
            'livewire.boqs.show',
            [
                'items' =>
                    $items,

                'reviewModalItem' => $reviewModalItem,

                'itemStats' =>
                    $itemStats,

                'reviewImpact' => $reviewModalItem ? $this->reviewImpact($reviewModalItem) : null,

                'adjustPreview' => $this->showBulkAdjust && is_numeric($this->adjustPercent) && abs((float) $this->adjustPercent) <= 500
                    ? app(\App\Services\BoqItemReview::class)->previewAdjustment($this->boq, array_map('intval', $this->selected), (float) $this->adjustPercent)
                    : null,

                'estimatePreview' => $this->estimatePlan !== null
                    ? app(\App\Services\BoqEstimateImporter::class)->preview($this->boq, $this->estimatePlan)
                    : null,

                'totals' =>
                    app(\App\Services\BoqTotals::class)->forBoq($this->boq),

                'locationSuggestions' =>
                    $this->showGenerateModal ? $this->locationSuggestions() : [],

                'priceImpact' => app(\App\Services\PriceImpact::class)->summary(
                    app(\App\Services\PriceImpact::class)->staleItems($this->boq)
                ),
            ]
        );
    }
}
