@php
    $user = Auth::user();
    $canProjects = $user?->hasPermission('projects.view');
    $canCreateProject = $user?->hasPermission('projects.create');
    $canPrices = $user?->hasPermission('hardware-prices.view');
    $canSubscriptions = $user?->hasPermission('subscriptions.view');
    $firstName = \Illuminate\Support\Str::before(trim((string) $user?->name), ' ') ?: $user?->name;
@endphp

<div class="boq-page-stack">
    <x-ui.flash />

    <x-ui.page-header
        :title="__('Dashboard')"
        :subtitle="__('Overview of your BOQ workspace.')"
        :eyebrow="__('Welcome back, :name', ['name' => $firstName])"
    >
        <x-slot:actions>
            @if($canCreateProject)
                <x-ui.button variant="secondary" icon="fa-folder-plus" :href="route('projects.create')">{{ __('New Project') }}</x-ui.button>
            @endif
            <x-ui.button icon="fa-file-circle-plus" :href="route('boqs.create')">{{ __('New BOQ') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.card
        :title="__('Today')"
        icon="fa-list-check"
        :subtitle="$todaySummary ?? __('Nothing needs your attention right now.')"
        :padded="false"
        aria-live="polite"
    >
        <x-slot:actions>
            @if($refreshedAt)
                <span class="text-xs text-slate-500" title="{{ \App\Support\Format::date($refreshedAt, true) }}">
                    {{ __('Updated :time', ['time' => \Illuminate\Support\Carbon::parse($refreshedAt)->diffForHumans()]) }}
                </span>
            @endif
            <button type="button" wire:click="refreshQueue" wire:loading.attr="disabled" wire:target="refreshQueue" class="boq-btn-ghost">
                <i class="fas fa-rotate" wire:loading.class="fa-spin" wire:target="refreshQueue" aria-hidden="true"></i>
                {{ __('Refresh') }}
            </button>
        </x-slot:actions>

        @if($today->isEmpty())
            <x-ui.empty-state
                icon="fa-circle-check"
                :title="__('You are up to date.')"
                :description="__('No overdue projects, items awaiting review or recent price changes. New work will appear here.')"
            />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach($today as $entry)
                    @php
                        $severity = match ($entry['severity']) {
                            \App\Services\TodayQueue::BLOCKING => ['color' => 'danger', 'label' => __('Urgent')],
                            \App\Services\TodayQueue::WARNING => ['color' => 'warning', 'label' => __('Needs action')],
                            default => ['color' => 'info', 'label' => __('For information')],
                        };
                    @endphp
                    <li class="px-5 py-4" wire:key="today-{{ $entry['key'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <a href="{{ $entry['url'] }}" class="boq-table-link inline-flex items-center gap-2">
                                    <i class="fas {{ $entry['icon'] }}" aria-hidden="true"></i>
                                    {{ $entry['title'] }}
                                </a>
                                <p class="mt-1 text-xs text-slate-500">{{ $entry['reason'] }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.badge :color="$severity['color']">{{ $severity['label'] }}</x-ui.badge>
                                <span class="text-lg font-semibold tabular-nums text-slate-900">{{ \App\Support\Format::number($entry['count'], 0) }}</span>
                                <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                                    <button type="button" class="boq-btn-ghost" @click="open = !open" :aria-expanded="open" aria-haspopup="true" title="{{ __('Hide this for now') }}">
                                        <i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>
                                        <span class="sr-only">{{ __('Hide this for now') }}</span>
                                    </button>
                                    <div x-show="open" x-cloak class="absolute right-0 z-20 mt-1 w-48 rounded-lg border border-slate-200 bg-white py-1 shadow-lg" role="menu">
                                        <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="deferEntry('{{ $entry['key'] }}', 1)" @click="open = false">{{ __('Remind me tomorrow') }}</button>
                                        <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="deferEntry('{{ $entry['key'] }}', 7)" @click="open = false">{{ __('Remind me next week') }}</button>
                                        <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="startDismiss('{{ $entry['key'] }}')" @click="open = false">{{ __('Dismiss with a reason') }}</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        @if($entry['records'] !== [])
                            <ul class="mt-3 grid gap-1">
                                @foreach($entry['records'] as $record)
                                    <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm">
                                        <a href="{{ $record['url'] }}" class="boq-table-link">
                                            {{ $record['label'] }}
                                            @if($record['sublabel'])
                                                <span class="boq-table-subtitle">{{ $record['sublabel'] }}</span>
                                            @endif
                                        </a>
                                        <span class="flex flex-wrap items-center gap-3 text-xs text-slate-500">
                                            @if($record['count'] !== null)
                                                <span>{{ trans_choice(':count item|:count items', $record['count'], ['count' => \App\Support\Format::number($record['count'], 0)]) }}</span>
                                            @endif
                                            @if($record['owner'])
                                                <span><i class="fas fa-user" aria-hidden="true"></i> {{ $record['owner'] }}</span>
                                            @endif
                                            @if($record['due'])
                                                <span><i class="fas fa-calendar" aria-hidden="true"></i> {{ \App\Support\Format::date($record['due']) }}</span>
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            @if($entry['count'] > count($entry['records']) && $entry['key'] !== 'price-changes')
                                <a href="{{ $entry['url'] }}" class="boq-link-button mt-2">{{ __('View all') }} <i class="fas fa-arrow-right text-[10px]" aria-hidden="true"></i></a>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($snoozed->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <button type="button" class="boq-link-button" wire:click="$toggle('showSnoozed')" aria-expanded="{{ $showSnoozed ? 'true' : 'false' }}">
                    <i class="fas {{ $showSnoozed ? 'fa-chevron-up' : 'fa-chevron-down' }} text-[10px]" aria-hidden="true"></i>
                    {{ trans_choice(':count hidden item|:count hidden items', $snoozed->count(), ['count' => $snoozed->count()]) }}
                </button>
                @if($showSnoozed)
                    <ul class="mt-2 grid gap-2">
                        @foreach($snoozed as $entry)
                            <li class="flex flex-wrap items-center justify-between gap-2 text-sm" wire:key="snoozed-{{ $entry['key'] }}">
                                <span class="min-w-0">
                                    <span class="font-medium text-slate-700">{{ $entry['title'] }}</span>
                                    <span class="text-xs text-slate-500">
                                        ({{ \App\Support\Format::number($entry['count'], 0) }})
                                        @if($entry['snooze']->action === \App\Models\TodayQueueSnooze::DEFER)
                                            · {{ __('Hidden until :date', ['date' => \App\Support\Format::date($entry['snooze']->until)]) }}
                                        @else
                                            · {{ __('Dismissed: :reason', ['reason' => $entry['snooze']->reason]) }}
                                        @endif
                                    </span>
                                </span>
                                <button type="button" class="boq-btn-ghost" wire:click="restoreEntry('{{ $entry['key'] }}')">{{ __('Show again') }}</button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </x-ui.card>

    @if($dismissingKey)
        <x-ui.modal wire:key="today-dismiss" id="today-dismiss" :title="__('Dismiss from Today')" icon="fa-eye-slash" size="sm" close="cancelDismiss" submit="confirmDismiss">
            <p class="mb-3 text-sm text-slate-600">{{ __('It stays hidden until new items of this kind appear. Only your own dashboard changes.') }}</p>
            <x-ui.field :label="__('Reason')" for="today-dismiss-reason" error="dismissReason" required>
                <textarea id="today-dismiss-reason" wire:model="dismissReason" rows="3" maxlength="500" required class="boq-field boq-textarea @error('dismissReason') has-error @enderror" placeholder="{{ __('e.g. Waiting for the client to confirm dates') }}"></textarea>
            </x-ui.field>
            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="cancelDismiss">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button type="submit" icon="fa-eye-slash" loading="confirmDismiss">{{ __('Dismiss') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif

    <div class="boq-stats-grid">
        <x-stat-card
            :label="__('Projects')"
            :value="\App\Support\Format::number($projectsCount ?? 0, 0)"
            icon="fa-folder-open"
            color="green"
            :href="$canProjects ? route('projects.index') : null"
        />
        <x-stat-card
            :label="__('BOQs')"
            :value="\App\Support\Format::number($boqsCount ?? 0, 0)"
            icon="fa-file-invoice-dollar"
            color="blue"
            :href="route('boqs.index')"
        />
        <x-stat-card
            :label="__('Hardware & Factory Prices')"
            :value="\App\Support\Format::number($hardwarePricesCount ?? 0, 0)"
            icon="fa-tags"
            color="amber"
            :href="$canPrices ? route('hardware-prices.index') : null"
        />
        @if($canSubscriptions)
            <x-stat-card
                :label="__('Subscription')"
                :value="$subscription ? ($subscription->plan?->name ?? __('Active')) : __('Free')"
                :hint="$subscription?->end_date ? __('Renews or ends on :date', ['date' => \App\Support\Format::date($subscription->end_date)]) : null"
                icon="fa-credit-card"
                color="purple"
                :href="route('subscriptions.index')"
            />
        @endif
    </div>

    <div class="grid gap-5 xl:grid-cols-3">
        <x-ui.card
            class="xl:col-span-2"
            :title="__('Recent Projects')"
            icon="fa-clock-rotate-left"
            :padded="false"
        >
            @if($canProjects)
                <x-slot:actions>
                    <a href="{{ route('projects.index') }}" class="boq-link-button">{{ __('View all') }} <i class="fas fa-arrow-right text-[10px]" aria-hidden="true"></i></a>
                </x-slot:actions>
            @endif

            @if(isset($recentProjects) && $recentProjects->isNotEmpty())
                <x-ui.table compact>
                    <thead>
                        <tr>
                            <th>{{ __('Name') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th>{{ __('Remaining') }}</th>
                            <th>{{ __('Progress') }}</th>
                            <th>{{ __('BOQs') }}</th>
                            <th class="text-right">{{ __('Contract Value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($recentProjects as $project)
                            <tr wire:key="recent-project-{{ $project->id }}">
                                <td>
                                    <a href="{{ route('projects.show', $project->id) }}" class="boq-table-link">{{ $project->name }}</a>
                                    @if($project->code)
                                        <div class="boq-table-subtitle">{{ $project->code }}</div>
                                    @endif
                                </td>
                                <td><x-ui.status :status="$project->status" /></td>
                                <td><x-project-deadline :project="$project" /></td>
                                <td class="w-36"><x-project-progress :project="$project" /></td>
                                <td>{{ \App\Support\Format::number($project->boqs_count ?? 0, 0) }}</td>
                                <td class="is-numeric font-semibold text-slate-900">
                                    <x-money :amount="$project->contract_value ?? 0" :currency="$project->currency" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.table>
            @else
                <x-ui.empty-state
                    icon="fa-folder-open"
                    :title="__('No projects yet.')"
                    :description="__('Create a project to organise your BOQs, pricing and reports.')"
                >
                    @if($canCreateProject)
                        <x-ui.button icon="fa-plus" :href="route('projects.create')">{{ __('Create your first project') }}</x-ui.button>
                    @endif
                </x-ui.empty-state>
            @endif
        </x-ui.card>

        <div class="flex flex-col gap-5">
            <x-ui.card :title="__('Quick Actions')" icon="fa-bolt">
                <div class="grid gap-2">
                    @if($canCreateProject)
                        <a href="{{ route('projects.create') }}" class="boq-action-tile">
                            <span class="boq-stat-icon"><i class="fas fa-folder-plus" aria-hidden="true"></i></span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-slate-900">{{ __('New Project') }}</span>
                                <span class="block text-xs text-slate-500">{{ __('Set up client, location and budget.') }}</span>
                            </span>
                        </a>
                    @endif

                    <a href="{{ route('boqs.create') }}" class="boq-action-tile">
                        <span class="boq-stat-icon"><i class="fas fa-file-arrow-up" aria-hidden="true"></i></span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-slate-900">{{ __('New BOQ') }}</span>
                            <span class="block text-xs text-slate-500">{{ __('Upload a spreadsheet or PDF and price it.') }}</span>
                        </span>
                    </a>

                    @if($canPrices)
                        <a href="{{ route('hardware-prices.index') }}" class="boq-action-tile">
                            <span class="boq-stat-icon"><i class="fas fa-magnifying-glass" aria-hidden="true"></i></span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-slate-900">{{ __('Search Materials') }}</span>
                                <span class="block text-xs text-slate-500">{{ __('Find current hardware and factory prices.') }}</span>
                            </span>
                        </a>

                        <a href="{{ route('hardware-prices.changes') }}" class="boq-action-tile">
                            <span class="boq-stat-icon"><i class="fas fa-arrow-trend-up" aria-hidden="true"></i></span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-slate-900">{{ __('Review Price Changes') }}</span>
                                <span class="block text-xs text-slate-500">{{ __('See which supplier prices moved and by how much.') }}</span>
                            </span>
                        </a>

                        <a href="{{ route('hardware-prices.compare') }}" class="boq-action-tile">
                            <span class="boq-stat-icon"><i class="fas fa-scale-balanced" aria-hidden="true"></i></span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-slate-900">{{ __('Compare Prices') }}</span>
                                <span class="block text-xs text-slate-500">{{ __('Side-by-side hardware and factory prices.') }}</span>
                            </span>
                        </a>
                    @endif

                    @if($canSubscriptions)
                        <a href="{{ route('plans.index') }}" class="boq-action-tile">
                            <span class="boq-stat-icon"><i class="fas fa-layer-group" aria-hidden="true"></i></span>
                            <span class="min-w-0">
                                <span class="block text-sm font-semibold text-slate-900">{{ __('View Plans') }}</span>
                                <span class="block text-xs text-slate-500">{{ __('Upgrade for more BOQs and features.') }}</span>
                            </span>
                        </a>
                    @endif
                </div>
            </x-ui.card>
        </div>
    </div>
</div>
