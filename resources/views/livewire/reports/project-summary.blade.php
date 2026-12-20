<div class="boq-page-stack">
    <x-ui.page-header :title="__('Project summary')" icon="fa-folder-tree" :subtitle="__('Status, dates, owners, review progress, outstanding issues and estimate totals for your projects.')" />

    <x-reports-nav />

    <div class="boq-panel">
        <div class="boq-toolbar border-b border-slate-200">
            <x-ui.field :label="__('Search')" for="ps-search" class="boq-toolbar-grow">
                <input id="ps-search" type="search" wire:model.live.debounce.300ms="search" class="boq-field" placeholder="{{ __('Name, code or client...') }}">
            </x-ui.field>
            <x-ui.field :label="__('Status')" for="ps-status" class="w-full sm:w-40">
                <select id="ps-status" wire:model.live="status" class="boq-field">
                    <option value="">{{ __('All') }}</option>
                    @foreach(['draft' => __('Draft'), 'active' => __('Active'), 'completed' => __('Completed'), 'archived' => __('Archived')] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field :label="__('Due from')" for="ps-from" class="w-full sm:w-40">
                <input id="ps-from" type="date" wire:model.live="dueFrom" class="boq-field">
            </x-ui.field>
            <x-ui.field :label="__('Due to')" for="ps-to" class="w-full sm:w-40">
                <input id="ps-to" type="date" wire:model.live="dueTo" class="boq-field">
            </x-ui.field>
        </div>

        @if($rows->isEmpty())
            <x-ui.empty-state icon="fa-folder-open" :title="__('No projects match these filters.')" />
        @else
            <x-ui.table compact>
                <thead>
                    <tr>
                        <th>{{ __('Project') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th>{{ __('Due') }}</th>
                        <th class="hidden lg:table-cell">{{ __('Owner') }}</th>
                        <th class="text-right">{{ __('BOQs') }}</th>
                        <th class="text-right">{{ __('Reviewed') }}</th>
                        <th class="text-right">{{ __('Outstanding') }}</th>
                        <th class="text-right">{{ __('Estimate') }}</th>
                        <th class="text-right">{{ __('Priced total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr wire:key="ps-{{ $row['id'] }}">
                            <td>
                                <a href="{{ route('projects.show', $row['id']) }}" class="boq-table-link">{{ $row['name'] }}</a>
                                @if($row['code'])<div class="boq-table-subtitle">{{ $row['code'] }}</div>@endif
                            </td>
                            <td><x-ui.status :status="$row['status']" /></td>
                            <td class="whitespace-nowrap">
                                {{ $row['due_date'] ? \App\Support\Format::date($row['due_date']) : '—' }}
                                <div class="text-xs {{ $row['deadline'] === __('Overdue') ? 'font-semibold text-red-600' : 'text-slate-500' }}">{{ $row['deadline'] }}</div>
                            </td>
                            <td class="hidden lg:table-cell">{{ $row['owner'] ?? '—' }}</td>
                            <td class="is-numeric">{{ \App\Support\Format::number($row['boqs'], 0) }}</td>
                            <td class="is-numeric">{{ $row['review_progress'] }}</td>
                            <td class="is-numeric text-xs">
                                {{ trans_choice(':count pending|:count pending', $row['pending'], ['count' => $row['pending']]) }}<br>
                                {{ trans_choice(':count unmatched|:count unmatched', $row['unmatched'], ['count' => $row['unmatched']]) }}<br>
                                {{ trans_choice(':count follow-up|:count follow-ups', $row['open_follow_ups'], ['count' => $row['open_follow_ups']]) }}
                            </td>
                            <td class="is-numeric"><x-money :amount="$row['estimated_amount']" :currency="$row['currency']" /></td>
                            <td class="is-numeric font-semibold"><x-money :amount="$row['generated_total']" :currency="$row['currency']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.table>
            <div class="px-5 py-3">{{ $projects->links() }}</div>
        @endif
    </div>
</div>
