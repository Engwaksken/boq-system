<div class="boq-page-stack">
    <x-ui.page-header :title="__('Actions & deadlines')" icon="fa-list-check" :subtitle="__('Open follow-ups, project deadlines and BOQ reviews, with owner, due date and age.')" />

    <x-reports-nav />

    <div class="boq-panel">
        <div class="boq-toolbar border-b border-slate-200">
            <x-ui.field :label="__('Type')" for="ar-type" class="w-full sm:w-48">
                <select id="ar-type" wire:model.live="type" class="boq-field">
                    <option value="">{{ __('All') }}</option>
                    <option value="follow-up">{{ __('Follow-ups') }}</option>
                    <option value="deadline">{{ __('Project deadlines') }}</option>
                    <option value="review">{{ __('BOQ reviews') }}</option>
                </select>
            </x-ui.field>
            <x-ui.field :label="__('Project')" for="ar-project" class="w-full sm:w-64">
                <select id="ar-project" wire:model.live="project" class="boq-field">
                    <option value="">{{ __('All projects') }}</option>
                    @foreach($projectOptions as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <label class="boq-check self-end pb-2">
                <input type="checkbox" wire:model.live="overdueOnly"> {{ __('Overdue only') }}
            </label>
        </div>

        @if($rows->isEmpty())
            <x-ui.empty-state icon="fa-circle-check" :title="__('Nothing outstanding.')" :description="__('No open follow-ups, approaching deadlines or items awaiting review.')" />
        @else
            <x-ui.table compact>
                <thead>
                    <tr>
                        <th>{{ __('Type') }}</th>
                        <th>{{ __('Issue') }}</th>
                        <th>{{ __('Project') }}</th>
                        <th>{{ __('Owner') }}</th>
                        <th>{{ __('Due') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th class="text-right">{{ __('Age (days)') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($rows as $index => $row)
                        <tr wire:key="ar-{{ $index }}">
                            <td class="whitespace-nowrap text-xs text-slate-500">{{ $row['type'] }}</td>
                            <td><a href="{{ $row['url'] }}" class="boq-table-link">{{ $row['issue'] }}</a></td>
                            <td>{{ $row['project'] ?? '—' }}</td>
                            <td>{{ $row['owner'] ?? '—' }}</td>
                            <td class="whitespace-nowrap">{{ $row['due_date'] ? \App\Support\Format::date($row['due_date']) : '—' }}</td>
                            <td><span @class(['text-xs font-semibold', 'text-red-600' => $row['overdue'], 'text-slate-600' => ! $row['overdue']])>{{ $row['status'] }}</span></td>
                            <td class="is-numeric">{{ \App\Support\Format::number($row['age_days'], 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.table>
        @endif
    </div>
</div>
