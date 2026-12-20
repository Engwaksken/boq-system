<div>
    <x-ui.card :title="__('Activity')" icon="fa-clock-rotate-left" :subtitle="__('Who changed what and when on this BOQ.')" :padded="false">
        @if($entries->isEmpty())
            <x-ui.empty-state icon="fa-clock-rotate-left" :title="__('No activity yet.')" :description="__('Reviews, approvals, rate changes and imports will be listed here.')" />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach($entries as $index => $entry)
                    <li class="flex flex-wrap items-start justify-between gap-2 px-5 py-3 text-sm" wire:key="activity-{{ $index }}">
                        <div class="min-w-0">
                            <p class="font-medium text-slate-900">{{ $entry['action'] }}</p>
                            @if($entry['detail'] !== '')
                                <p class="text-xs text-slate-600 [overflow-wrap:anywhere]">{{ $entry['detail'] }}</p>
                            @endif
                        </div>
                        <p class="shrink-0 text-right text-xs text-slate-500">
                            {{ $entry['user'] ?? __('System') }}<br>
                            <time datetime="{{ $entry['at']?->toIso8601String() }}">{{ \App\Support\Format::date($entry['at'], true) }}</time>
                        </p>
                    </li>
                @endforeach
            </ul>
            @if($hasMore)
                <div class="border-t border-slate-100 px-5 py-3">
                    <button type="button" class="boq-link-button" wire:click="showMore">{{ __('Show more') }}</button>
                </div>
            @endif
        @endif
    </x-ui.card>
</div>
