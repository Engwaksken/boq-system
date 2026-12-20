<div class="boq-page-stack">
    <x-ui.page-header :title="__('Adoption')" icon="fa-chart-simple" :subtitle="__('Is the platform helping your team? Measured from recorded work, never from BOQ contents.')" />

    <x-reports-nav />

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="boq-segmented" role="radiogroup" aria-label="{{ __('Period') }}">
            @foreach(['7' => __('Last 7 days'), '30' => __('Last 30 days'), '90' => __('Last 90 days')] as $value => $label)
                <label class="{{ $period === $value ? 'is-active' : '' }} cursor-pointer">
                    <input type="radio" wire:model.live="period" value="{{ $value }}" class="sr-only"> {{ $label }}
                </label>
            @endforeach
        </div>
        <p class="text-xs text-slate-500">{{ __('Compared with the :days days before. Goals are proposed pilot targets, not results.', ['days' => $period]) }}</p>
    </div>

    <x-ui.card :padded="false">
        <x-ui.table>
            <thead>
                <tr>
                    <th>{{ __('Measure') }}</th>
                    <th class="text-right">{{ __('This period') }}</th>
                    <th class="text-right">{{ __('Previous period') }}</th>
                    <th>{{ __('Trend') }}</th>
                    <th>{{ __('Pilot goal') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                    <tr wire:key="metric-{{ $row['key'] }}">
                        <td>
                            <span class="font-semibold text-slate-900">{{ $row['label'] }}</span>
                            <span class="block text-xs text-slate-500">{{ $row['definition'] }}</span>
                        </td>
                        <td class="is-numeric font-semibold">{{ $row['value'] ?? __('No data yet') }}</td>
                        <td class="is-numeric text-slate-500">{{ $row['previous'] ?? '—' }}</td>
                        <td>
                            @if($row['better'] === true)
                                <span class="text-xs font-semibold text-emerald-700"><i class="fas fa-arrow-trend-up" aria-hidden="true"></i> {{ __('Better') }}</span>
                            @elseif($row['better'] === false)
                                <span class="text-xs font-semibold text-red-600"><i class="fas fa-arrow-trend-down" aria-hidden="true"></i> {{ __('Worse') }}</span>
                            @else
                                <span class="text-xs text-slate-500">—</span>
                            @endif
                        </td>
                        <td class="text-xs text-slate-600">{{ $row['goal'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.table>
    </x-ui.card>
</div>
