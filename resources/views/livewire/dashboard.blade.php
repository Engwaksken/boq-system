@php
    $user = Auth::user();
    $canProjects = $user?->hasPermission('projects.view');
    $canCreateProject = $user?->hasPermission('projects.create');
    $canPrices = $user?->hasPermission('hardware-prices.view');
    $canSubscriptions = $user?->hasPermission('subscriptions.view');
    $firstName = \Illuminate\Support\Str::before(trim((string) $user?->name), ' ') ?: $user?->name;

    $severityStyle = [
        \App\Services\TodayQueue::BLOCKING => ['badge' => 'danger', 'label' => __('Urgent'), 'bar' => 'border-l-red-500', 'icon' => 'text-red-600 bg-red-50'],
        \App\Services\TodayQueue::WARNING => ['badge' => 'warning', 'label' => __('Needs action'), 'bar' => 'border-l-amber-400', 'icon' => 'text-amber-600 bg-amber-50'],
        \App\Services\TodayQueue::INFO => ['badge' => 'info', 'label' => __('For information'), 'bar' => 'border-l-sky-400', 'icon' => 'text-sky-600 bg-sky-50'],
    ];

    $quickActions = array_values(array_filter([
        $canCreateProject ? ['route' => route('projects.create'), 'icon' => 'fa-folder-plus', 'label' => __('New Project'), 'hint' => __('Set up client, location and budget.')] : null,
        ['route' => route('boqs.create'), 'icon' => 'fa-file-arrow-up', 'label' => __('New BOQ'), 'hint' => __('Upload a spreadsheet or PDF and price it.')],
        $canPrices ? ['route' => route('hardware-prices.index'), 'icon' => 'fa-magnifying-glass', 'label' => __('Search Materials'), 'hint' => __('Find current hardware and factory prices.')] : null,
        $canPrices ? ['route' => route('hardware-prices.changes'), 'icon' => 'fa-arrow-trend-up', 'label' => __('Review Price Changes'), 'hint' => __('See which supplier prices moved and by how much.')] : null,
        $canPrices ? ['route' => route('hardware-prices.compare'), 'icon' => 'fa-scale-balanced', 'label' => __('Compare Prices'), 'hint' => __('Side-by-side hardware and factory prices.')] : null,
        $canProjects && $user?->hasPermission('reports.view') ? ['route' => route('reports.actions'), 'icon' => 'fa-list-check', 'label' => __('Follow-ups & Deadlines'), 'hint' => __('Assign, reschedule and track open work across projects.')] : null,
        $canProjects && $user?->hasPermission('reports.view') ? ['route' => route('reports.projects'), 'icon' => 'fa-folder-tree', 'label' => __('Project Summary'), 'hint' => __('Status, review progress and totals for every project.')] : null,
        $canSubscriptions ? ['route' => route('plans.index'), 'icon' => 'fa-layer-group', 'label' => __('View Plans'), 'hint' => __('Upgrade for more BOQs and features.')] : null,
    ]));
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

    {{-- Getting started: shown until every step is done --}}
    @if($checklist)
        @php($doneSteps = collect($checklist)->where('done', true)->count())
        <x-ui.collapse-card key="dashboard-getting-started" :title="__('Getting started')" icon="fa-flag-checkered"
            :subtitle="__(':done of :total steps done', ['done' => $doneSteps, 'total' => count($checklist)])">
            @if($canCreateSample)
                <x-slot:actions>
                    <x-ui.button variant="secondary" icon="fa-wand-magic-sparkles" wire:click="createSampleProject" loading="createSampleProject" :title="__('Creates a labelled sample project with a small BOQ you can practise on')">{{ __('Try a sample project') }}</x-ui.button>
                </x-slot:actions>
            @endif
            <ol class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                @foreach($checklist as $step)
                    <li class="flex items-start gap-3 rounded-lg border px-3 py-2 {{ $step['done'] ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200' }}">
                        <i class="fas {{ $step['done'] ? 'fa-circle-check text-emerald-600' : 'fa-circle text-slate-300' }} mt-0.5" aria-hidden="true"></i>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold {{ $step['done'] ? 'text-emerald-800 line-through' : 'text-slate-900' }}">
                                @if(! $step['done'] && $step['url'])<a href="{{ $step['url'] }}" class="boq-table-link">{{ $step['label'] }}</a>@else{{ $step['label'] }}@endif
                                <span class="sr-only">{{ $step['done'] ? __('done') : __('to do') }}</span>
                            </span>
                            <span class="block text-xs text-slate-500">{{ $step['hint'] }}</span>
                        </span>
                    </li>
                @endforeach
            </ol>
        </x-ui.collapse-card>
    @endif

    {{-- At a glance --}}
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

    <div class="flex flex-wrap items-center justify-end gap-2">
        <button type="button" class="boq-btn-ghost boq-btn-sm" x-data @click="$dispatch('collapse-cards', true)">
            <i class="fas fa-up-right-and-down-left-from-center" aria-hidden="true"></i> {{ __('Expand all') }}
        </button>
        <button type="button" class="boq-btn-ghost boq-btn-sm" x-data @click="$dispatch('collapse-cards', false)">
            <i class="fas fa-down-left-and-up-right-to-center" aria-hidden="true"></i> {{ __('Collapse all') }}
        </button>
    </div>

    <div class="grid items-start gap-5 xl:grid-cols-3">
        <div class="flex min-w-0 flex-col gap-5 xl:col-span-2">

            {{-- Today: what needs attention --}}
            <x-ui.collapse-card
                key="dashboard-today"
                :title="__('Today')"
                icon="fa-list-check"
                :subtitle="$todaySummary ?? __('Nothing needs your attention right now.')"
                :padded="false"
                aria-live="polite"
            >
                <x-slot:actions>
                    @if($today->isNotEmpty())
                        <span class="boq-badge">{{ \App\Support\Format::number($today->count(), 0) }}</span>
                    @endif
                    <button type="button" wire:click="refreshQueue" wire:loading.attr="disabled" wire:target="refreshQueue" class="boq-btn-ghost boq-btn-sm"
                        title="{{ $refreshedAt ? __('Updated :time', ['time' => \Illuminate\Support\Carbon::parse($refreshedAt)->diffForHumans()]) : __('Refresh') }}">
                        <i class="fas fa-rotate" wire:loading.class="fa-spin" wire:target="refreshQueue" aria-hidden="true"></i>
                        <span class="sr-only sm:not-sr-only">{{ __('Refresh') }}</span>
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
                            @php($style = $severityStyle[$entry['severity']])
                            <li class="border-l-4 {{ $style['bar'] }}" wire:key="today-{{ $entry['key'] }}" x-data="{ details: false }">
                                <div class="flex items-center gap-3 px-4 py-3">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg {{ $style['icon'] }}">
                                        <i class="fas {{ $entry['icon'] }}" aria-hidden="true"></i>
                                    </span>

                                    <button type="button" class="flex min-w-0 flex-1 items-center gap-3 text-left" @click="details = ! details" :aria-expanded="details.toString()">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-semibold text-slate-900">{{ $entry['title'] }}@if($entry['focus'] ?? false)<span class="ml-2 align-middle text-[10px] font-medium uppercase tracking-wide text-emerald-700" title="{{ __('Shown first for your role') }}">{{ __('Your role') }}</span>@endif</span>
                                            <span class="block truncate text-xs text-slate-500">{{ $entry['reason'] }}</span>
                                        </span>
                                        <span class="hidden sm:inline-flex"><x-ui.badge :color="$style['badge']">{{ $style['label'] }}</x-ui.badge></span>
                                        <span class="min-w-[2.5rem] text-right text-lg font-semibold tabular-nums text-slate-900">{{ \App\Support\Format::number($entry['count'], 0) }}</span>
                                        <i class="fas fa-chevron-down text-xs text-slate-400 transition-transform duration-200" :class="details ? 'rotate-180' : ''" aria-hidden="true"></i>
                                        <span class="sr-only" x-text="details ? @js(__('Hide details')) : @js(__('Show details'))"></span>
                                    </button>

                                    <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                                        <button type="button" class="boq-btn-ghost boq-btn-sm" @click="open = !open" :aria-expanded="open" aria-haspopup="true" title="{{ __('Hide this for now') }}">
                                            <i class="fas fa-ellipsis-vertical" aria-hidden="true"></i>
                                            <span class="sr-only">{{ __('Hide this for now') }}</span>
                                        </button>
                                        <div x-show="open" x-cloak class="absolute right-0 z-20 mt-1 w-52 rounded-lg border border-slate-200 bg-white py-1 shadow-lg" role="menu">
                                            <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="deferEntry('{{ $entry['key'] }}', 1)" @click="open = false">{{ __('Remind me tomorrow') }}</button>
                                            <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="deferEntry('{{ $entry['key'] }}', 7)" @click="open = false">{{ __('Remind me next week') }}</button>
                                            <button type="button" role="menuitem" class="block w-full px-4 py-2 text-left text-sm hover:bg-slate-50" wire:click="startDismiss('{{ $entry['key'] }}')" @click="open = false">{{ __('Dismiss with a reason') }}</button>
                                        </div>
                                    </div>
                                </div>

                                <div x-show="details" x-collapse x-cloak class="px-4 pb-3 sm:ps-16">
                                    @if($entry['records'] !== [])
                                        <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                            @foreach($entry['records'] as $record)
                                                <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-3 py-2 text-sm">
                                                    <a href="{{ $record['url'] }}" class="boq-table-link min-w-0 truncate">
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
                                                        @if(! empty($record['action']))
                                                            <a href="{{ $record['action']['url'] }}" class="boq-link-button"><i class="fas fa-pen text-[10px]" aria-hidden="true"></i> {{ $record['action']['label'] }}</a>
                                                        @endif
                                                    </span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    <a href="{{ $entry['url'] }}" class="boq-link-button mt-2">
                                        {{ $entry['count'] > count($entry['records']) && $entry['records'] !== [] ? __('View all') : __('Open') }}
                                        <i class="fas fa-arrow-right text-[10px]" aria-hidden="true"></i>
                                    </a>
                                </div>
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
                                        <button type="button" class="boq-btn-ghost boq-btn-sm" wire:click="restoreEntry('{{ $entry['key'] }}')">{{ __('Show again') }}</button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            </x-ui.collapse-card>

            {{-- Recent projects --}}
            <x-ui.collapse-card
                key="dashboard-recent-projects"
                :title="__('Recent Projects')"
                icon="fa-clock-rotate-left"
                :subtitle="__('The five most recently created projects.')"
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
                                <th>{{ __('Project') }}</th>
                                <th>{{ __('Status') }}</th>
                                <th class="hidden md:table-cell">{{ __('Remaining') }}</th>
                                <th class="hidden lg:table-cell">{{ __('Progress') }}</th>
                                <th class="text-right">{{ __('Contract Value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($recentProjects as $project)
                                <tr wire:key="recent-project-{{ $project->id }}">
                                    <td>
                                        <a href="{{ route('projects.show', $project->id) }}" class="boq-table-link">{{ $project->name }}</a>
                                        <div class="boq-table-subtitle">
                                            {{ $project->code }}
                                            @if($project->code) · @endif
                                            {{ trans_choice(':count BOQ|:count BOQs', $project->boqs_count ?? 0, ['count' => \App\Support\Format::number($project->boqs_count ?? 0, 0)]) }}
                                        </div>
                                    </td>
                                    <td><x-ui.status :status="$project->status" /></td>
                                    <td class="hidden md:table-cell"><x-project-deadline :project="$project" /></td>
                                    <td class="hidden w-36 lg:table-cell"><x-project-progress :project="$project" /></td>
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
            </x-ui.collapse-card>
        </div>

        {{-- Quick actions --}}
        <x-ui.collapse-card key="dashboard-quick-actions" :title="__('Quick Actions')" icon="fa-bolt">
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-2">
                @foreach($quickActions as $action)
                    <a href="{{ $action['route'] }}" class="flex flex-col items-center gap-2 rounded-lg border border-slate-200 px-3 py-4 text-center transition hover:border-slate-300 hover:bg-slate-50" title="{{ $action['hint'] }}">
                        <span class="boq-stat-icon"><i class="fas {{ $action['icon'] }}" aria-hidden="true"></i></span>
                        <span class="text-xs font-semibold text-slate-800">{{ $action['label'] }}</span>
                        <span class="sr-only">{{ $action['hint'] }}</span>
                    </a>
                @endforeach
            </div>
        </x-ui.collapse-card>
    </div>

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
</div>
