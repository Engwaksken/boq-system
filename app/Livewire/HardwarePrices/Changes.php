<?php

namespace App\Livewire\HardwarePrices;

use App\Services\HardwarePriceChanges;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Recent price changes across every item the user can see (general market
 * prices and their organisation's own), newest or biggest first. Each item
 * links to its page for the full month-by-month history.
 */
#[Layout('layouts.app')]
class Changes extends Component
{
    use \App\Livewire\Concerns\ExportsTables;
    use \App\Livewire\Concerns\UsesPreferredPerPage;
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    /** Days to look back, or "all". */
    #[Url(except: '30')]
    public string $period = '30';

    /** '' = both, 'up' = increases, 'down' = decreases. */
    #[Url(except: '')]
    public string $direction = '';

    #[Url(except: '')]
    public string $category = '';

    /** '' = all, 'general' = shared market prices, 'mine' = my organisation's. */
    #[Url(except: '')]
    public string $source = '';

    /** recent = newest change first, up = biggest rise first, down = biggest fall first. */
    #[Url(except: 'recent')]
    public string $sort = 'recent';

    /** changed | new | unavailable */
    #[Url(except: 'changed')]
    public string $kind = 'changed';

    /** Changes since this user last opened the page (shown once, then marked seen). */
    public int $sinceLastVisit = 0;

    public ?string $lastVisitAt = null;

    public int $perPage = 20;

    public function mount(HardwarePriceChanges $changes): void
    {
        $user = auth()->user();
        if ($user->price_changes_seen_at !== null) {
            $this->lastVisitAt = \Illuminate\Support\Carbon::parse($user->price_changes_seen_at)->toIso8601String();
            $this->sinceLastVisit = $changes->base($user->organisation_id, HardwarePriceChanges::filters(['period' => 'all']))
                ->where('price_changed_at', '>', $user->price_changes_seen_at)
                ->count();
        }
        $user->forceFill(['price_changes_seen_at' => now()])->saveQuietly();
    }

    public function updated(string $property): void
    {
        // Ignore tampered values instead of building a broken query.
        $valid = HardwarePriceChanges::filters($this->filterValues());
        foreach (['period', 'direction', 'source', 'sort', 'kind'] as $key) {
            $this->{$key} = $valid[$key];
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'period', 'direction', 'category', 'source', 'sort', 'kind']);
        $this->resetPage();
    }

    private function filterValues(): array
    {
        return [
            'search' => $this->search,
            'period' => $this->period,
            'direction' => $this->direction,
            'category' => $this->category,
            'source' => $this->source,
            'sort' => $this->sort,
            'kind' => $this->kind,
        ];
    }

    public function render(HardwarePriceChanges $changes)
    {
        $organisationId = auth()->user()->organisation_id;
        $filters = HardwarePriceChanges::filters($this->filterValues());
        $base = $changes->base($organisationId, $filters);

        return view('livewire.hardware-prices.changes', [
            'changes' => $changes->list($base, $filters)->paginate($this->exportPageSize($this->perPage)),
            // Summary for the chosen period, source, category and search (both directions).
            'stats' => $changes->stats($base),
            'categories' => $changes->categories($organisationId),
            'hasOwnPrices' => $organisationId !== null,
            'kindCounts' => collect(HardwarePriceChanges::KINDS)->mapWithKeys(fn ($kind) => [
                $kind => $changes->base($organisationId, HardwarePriceChanges::filters(['kind' => $kind] + $this->filterValues()))->count(),
            ])->all(),
        ]);
    }
}
