@php
    $fmt = fn ($value, $suffix = '') => $value !== null && $value !== '' ? \App\Support\Format::number((float) $value, 2).$suffix : '—';
    $text = fn ($value) => filled($value) ? $value : '—';
    $compareHint = __('Select items above and click "Compare Selected" to see the side-by-side comparison.');
@endphp

<div class="boq-page-stack">
    <x-ui.page-header
        :title="__('Compare Hardware Prices')"
        icon="fa-scale-balanced"
        :subtitle="__('Select 2 to 10 items to compare side by side')"
    >
        <x-slot:actions>
            <x-ui.button variant="secondary" icon="fa-arrow-left" :href="route('hardware-prices.index')">{{ __('Back') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.flash :keys="['error', 'status', 'message']" />

    @if($recent->isNotEmpty() || $saved->isNotEmpty())
        <div class="grid gap-5 lg:grid-cols-2">
            @if($recent->isNotEmpty())
                <x-ui.collapse-card key="compare-recent" :title="__('Recently viewed')" icon="fa-clock-rotate-left">
                    <div class="flex flex-wrap gap-2">
                        @foreach($recent as $item)
                            <button type="button" wire:click="addToSelection({{ $item->id }})" class="boq-btn-ghost boq-btn-sm" title="{{ __('Add to comparison') }}">
                                <i class="fas fa-plus text-[10px]" aria-hidden="true"></i> {{ $item->item_name }} · <x-money :amount="$item->price" :currency="$item->currency" />
                            </button>
                        @endforeach
                    </div>
                </x-ui.collapse-card>
            @endif
            @if($saved->isNotEmpty())
                <x-ui.collapse-card key="compare-saved" :title="__('Saved comparisons')" icon="fa-floppy-disk">
                    <ul class="grid gap-1 text-sm">
                        @foreach($saved as $comparisonRow)
                            <li class="flex items-center justify-between gap-2" wire:key="saved-{{ $comparisonRow->id }}">
                                <button type="button" wire:click="loadComparison({{ $comparisonRow->id }})" class="boq-table-link text-left">{{ $comparisonRow->name }}</button>
                                <span class="flex items-center gap-2 text-xs text-slate-500">
                                    {{ trans_choice(':count item|:count items', count(json_decode($comparisonRow->hardware_price_ids, true) ?: []), ['count' => count(json_decode($comparisonRow->hardware_price_ids, true) ?: [])]) }}
                                    <button type="button" wire:click="deleteComparison({{ $comparisonRow->id }})" class="boq-btn-ghost boq-btn-sm" title="{{ __('Delete') }}"><i class="fas fa-trash" aria-hidden="true"></i><span class="sr-only">{{ __('Delete') }}</span></button>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.collapse-card>
            @endif
        </div>
    @endif

    <x-ui.card :title="__('Select Items')" icon="fa-list-check">
        <x-slot:actions>
            <button type="button" wire:click="compare" wire:loading.attr="disabled" wire:target="compare" class="boq-btn-primary">
                <i class="fas fa-scale-balanced" wire:loading.remove wire:target="compare" aria-hidden="true"></i>
                <i class="fas fa-spinner fa-spin" wire:loading wire:target="compare" aria-hidden="true"></i>
                {{ __('Compare Selected') }}
                <span class="rounded-full bg-white/20 px-1.5 text-xs tabular-nums" x-data x-text="($wire.selectedIds || []).length">{{ count($selectedIds ?? []) }}</span>
            </button>
        </x-slot:actions>

        @if(isset($prices) && $prices->isNotEmpty())
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                @foreach($prices as $item)
                    <label class="boq-radio-card" wire:key="compare-option-{{ $item->id }}">
                        <input type="checkbox" wire:model="selectedIds" value="{{ $item->id }}">
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-semibold text-slate-900">{{ $item->item_name }}</span>
                            <span class="block text-xs text-slate-500">
                                <x-money :amount="$item->price" :currency="$item->currency" />
                                @if($item->supplier) · {{ $item->supplier }} @endif
                                @if($item->location) · {{ $item->location }} @endif
                            </span>
                        </span>
                    </label>
                @endforeach
            </div>
        @else
            <x-ui.empty-state icon="fa-box-open" :title="__('No items available to compare.')" :description="__('Add hardware or factory prices first.')">
                <x-ui.button variant="secondary" size="sm" :href="route('hardware-prices.index')">{{ __('Market Prices') }}</x-ui.button>
            </x-ui.empty-state>
        @endif
    </x-ui.card>

    @if(isset($comparison) && count($comparison) > 0)
        <div class="rounded-xl border px-4 py-3 text-sm {{ ($summary['comparable'] ?? false) ? 'border-sky-200 bg-sky-50 text-sky-900' : 'border-amber-300 bg-amber-50 text-amber-900' }}" role="status">
            @if($summary['comparable'] ?? false)
                <i class="fas fa-scale-balanced" aria-hidden="true"></i>
                {{ __('Ranked on a like-for-like basis: :basis.', ['basis' => $summary['basis']['description'] ?? '']) }}
                @if(($summary['excluded'] ?? 0) > 0)
                    {{ trans_choice(':count offer is shown but not ranked (see notes).|:count offers are shown but not ranked (see notes).', $summary['excluded'], ['count' => $summary['excluded']]) }}
                @endif
            @else
                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                {{ __('These offers cannot be ranked: they have different unit types, currencies or tax bases. No currency is converted.') }}
            @endif
        </div>

        <div class="flex flex-wrap items-end gap-2">
            <x-ui.field :label="__('Save this comparison')" for="compare-save-name" error="saveName">
                <input id="compare-save-name" type="text" wire:model="saveName" maxlength="120" class="boq-field" placeholder="{{ __('e.g. Cement suppliers, Kampala') }}">
            </x-ui.field>
            <x-ui.button variant="secondary" icon="fa-floppy-disk" wire:click="saveComparison" loading="saveComparison">{{ __('Save') }}</x-ui.button>
        </div>

        <x-ui.card :title="__('Comparison')" icon="fa-table-columns" :padded="false">
            @php
                $rows = [
                    __('Brand') => fn ($i) => $text($i['brand'] ?? null),
                    __('Category') => fn ($i) => $text($i['category'] ?? null),
                    __('Specification') => fn ($i) => $text($i['specification'] ?? null),
                    __('Unit') => fn ($i) => $text($i['unit'] ?? null),
                    __('Supplier') => fn ($i) => $text($i['supplier'] ?? null),
                    __('Location') => fn ($i) => $text($i['location'] ?? null),
                    __('Fetched At') => fn ($i) => (\App\Support\Format::date($i['fetched_at'] ?? null, true) ?? '—').(($i['is_stale'] ?? false) ? ' · '.__('Stale') : ''),
                    __('Valid until') => fn ($i) => \App\Support\Format::date($i['valid_until'] ?? null) ?? '—',
                    __('Tax') => fn ($i) => ($i['tax_inclusive'] ?? null) === null ? __('Not stated') : (($i['tax_inclusive']) ? __('Tax included') : __('Tax excluded')),
                    __('Delivery terms') => fn ($i) => $text($i['delivery_terms'] ?? null),
                    __('Price per base unit') => fn ($i) => ($i['unit_price'] ?? null) !== null ? \App\Support\Format::number((float) $i['unit_price'], 2).' / '.$i['base_unit'] : '—',
                    __('Conversion') => fn ($i) => $text($i['conversion_assumption'] ?? null),
                    __('Ranking note') => fn ($i) => ($i['comparable'] ?? false) ? __('Ranked') : ($i['comparison_note'] ?? __('Not ranked')),
                    __('Lowest') => fn ($i) => $fmt($i['price_history']['lowest'] ?? null),
                    __('Highest') => fn ($i) => $fmt($i['price_history']['highest'] ?? null),
                    __('Average') => fn ($i) => $fmt($i['price_history']['average'] ?? null),
                    __('Change') => fn ($i) => $fmt($i['price_history']['change'] ?? null),
                    __('Change %') => fn ($i) => $fmt($i['price_history']['change_percent'] ?? null, '%'),
                ];
            @endphp

            <x-ui.table>
                <thead>
                    <tr>
                        <th class="w-40">{{ __('Attribute') }}</th>
                        @foreach($comparison as $item)
                            <th class="min-w-[11rem] normal-case tracking-normal">
                                <span class="block text-sm font-semibold text-slate-900">{{ $item['item_name'] }}</span>
                                @if(isset($summary) && is_array($summary))
                                    <span class="mt-1 flex flex-wrap gap-1">
                                        @if(($summary['best_value'] ?? null) === $item['id'])
                                            <x-ui.badge color="success" icon="fa-award">{{ __('Best Value') }}</x-ui.badge>
                                        @endif
                                        @if(($summary['lowest_price'] ?? null) === $item['id'])
                                            <x-ui.badge color="info" icon="fa-arrow-down">{{ __('Lowest Price') }}</x-ui.badge>
                                        @endif
                                        @if(($summary['best_rated'] ?? null) === $item['id'])
                                            <x-ui.badge color="purple" icon="fa-star">{{ __('Best Rated') }}</x-ui.badge>
                                        @endif
                                    </span>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    <tr class="bg-slate-50">
                        <td class="font-semibold text-slate-500">{{ __('Price') }}</td>
                        @foreach($comparison as $item)
                            <td class="text-base font-bold text-slate-900"><x-money :amount="$item['price'] ?? 0" :currency="$item['currency'] ?? null" /></td>
                        @endforeach
                    </tr>

                    @foreach($rows as $label => $value)
                        <tr>
                            <td class="font-semibold text-slate-500">{{ $label }}</td>
                            @foreach($comparison as $item)
                                <td>{{ $value($item) }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    <tr class="bg-slate-50">
                        <td class="font-semibold text-slate-500">{{ __('AI Rating') }}</td>
                        @foreach($comparison as $item)
                            @php $overall = $item['rating']['overall'] ?? null; @endphp
                            <td>
                                <x-ui.badge :color="$overall === null ? 'neutral' : ($overall >= 80 ? 'success' : ($overall >= 60 ? 'warning' : 'danger'))">
                                    {{ $overall ?? '—' }}/100
                                </x-ui.badge>
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </x-ui.table>
        </x-ui.card>
    @elseif(isset($prices) && $prices->isNotEmpty())
        <x-ui.card>
            <x-ui.empty-state
                icon="fa-scale-balanced"
                :title="__('Nothing compared yet')"
                :description="$compareHint"
            />
        </x-ui.card>
    @endif
</div>
