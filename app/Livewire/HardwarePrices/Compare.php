<?php

namespace App\Livewire\HardwarePrices;

use App\Http\Controllers\Api\HardwarePriceController;
use App\Models\HardwarePrice;
use Illuminate\Http\Request;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class Compare extends Component
{
    use \App\Livewire\Concerns\ExportsTables;

    protected function exportViewData(): array
    {
        abort_unless(count(array_filter($this->selectedIds)) >= 2 && count(array_filter($this->selectedIds)) <= 10, 422, 'Select 2 to 10 items to compare.');
        $this->comparison = null;
        $this->compare();

        return ['comparison' => $this->comparison ?? []];
    }
    public array $selectedIds = [];

    public $comparison = null;

    public $summary = null;

    public $prices;

    /** Name for saving the current selection as a comparison. */
    public string $saveName = '';

    public function mount(): void
    {
        $this->prices = HardwarePrice::query()
            ->active()
            ->visibleTo(auth()->user()->organisation_id)
            ->orderBy('item_name')
            ->get(['id', 'item_name', 'brand', 'category', 'price', 'currency', 'supplier', 'location']);
    }

    public function compare(): void
    {
        $ids = array_values(array_filter($this->selectedIds));

        if (count($ids) < 2 || count($ids) > 10) {
            session()->flash('error', 'Please select 2 to 10 items to compare.');

            return;
        }

        $request = Request::create('/api/v1/hardware-prices/compare', 'POST', ['ids' => $ids]);
        $request->setUserResolver(fn () => auth()->user());

        $response = app(HardwarePriceController::class)->compare($request);
        $payload = json_decode($response->getContent(), true);

        if (($payload['success'] ?? false) === false) {
            session()->flash('error', $payload['message'] ?? 'Comparison failed.');

            return;
        }

        $this->comparison = $payload['data']['items'];
        $this->summary = $payload['data']['summary'];
    }

    /** Save the selected prices as a named comparison to reopen later. */
    public function saveComparison(): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($this->selectedIds))));
        $this->validate(['saveName' => ['required', 'string', 'max:120']], [], ['saveName' => __('name')]);
        if (count($ids) < 2 || count($ids) > 10) {
            $this->addError('saveName', __('Select 2 to 10 items to compare.'));

            return;
        }

        \Illuminate\Support\Facades\DB::table('saved_comparisons')->insert([
            'user_id' => auth()->id(),
            'name' => trim($this->saveName),
            'hardware_price_ids' => json_encode($ids),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->saveName = '';
        session()->flash('status', __('Comparison saved.'));
    }

    public function loadComparison(int $id): void
    {
        $saved = \Illuminate\Support\Facades\DB::table('saved_comparisons')->where('user_id', auth()->id())->where('id', $id)->first();
        abort_unless($saved, 404);

        $visible = $this->prices->pluck('id')->all();
        $this->selectedIds = array_values(array_map('strval', array_intersect(json_decode($saved->hardware_price_ids, true) ?: [], $visible)));
        $this->comparison = null;
        $this->compare();
    }

    public function deleteComparison(int $id): void
    {
        \Illuminate\Support\Facades\DB::table('saved_comparisons')->where('user_id', auth()->id())->where('id', $id)->delete();
    }

    public function addToSelection(int $id): void
    {
        if ($this->prices->contains('id', $id) && ! in_array((string) $id, array_map('strval', $this->selectedIds), true) && count($this->selectedIds) < 10) {
            $this->selectedIds[] = (string) $id;
        }
    }

    public function render()
    {
        $visible = $this->prices->pluck('id')->all();

        return view('livewire.hardware-prices.compare', [
            'saved' => \Illuminate\Support\Facades\DB::table('saved_comparisons')->where('user_id', auth()->id())->latest()->limit(20)->get(),
            'recent' => \App\Models\HardwarePrice::query()
                ->join('recent_price_views', 'recent_price_views.hardware_price_id', '=', 'hardware_prices.id')
                ->where('recent_price_views.user_id', auth()->id())
                ->whereIn('hardware_prices.id', $visible)
                ->orderByDesc('recent_price_views.viewed_at')
                ->limit(8)
                ->get(['hardware_prices.id', 'hardware_prices.item_name', 'hardware_prices.price', 'hardware_prices.currency', 'hardware_prices.unit']),
        ]);
    }
}
