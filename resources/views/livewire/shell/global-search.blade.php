<div
    x-data="{
        open: false,
        active: -1,
        results() { return [...this.$refs.list?.querySelectorAll('[data-search-result]') ?? []]; },
        show() { this.open = true; this.active = -1; this.$nextTick(() => this.$refs.input.focus()); },
        hide() { this.open = false; },
        move(step) {
            const items = this.results();
            if (! items.length) { return; }
            this.active = (this.active + step + items.length) % items.length;
            items[this.active].scrollIntoView({ block: 'nearest' });
        },
        go() {
            const item = this.results()[this.active] ?? this.results()[0];
            if (item) { window.location.href = item.href; }
        },
        typing(e) { return ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName) || e.target.isContentEditable; },
    }"
    x-on:keydown.window.prevent.ctrl.k="show()"
    x-on:keydown.window.prevent.meta.k="show()"
    x-on:keydown.window.slash="if (! typing($event) && ! open) { $event.preventDefault(); show(); }"
    x-on:open-global-search.window="show()"
    class="contents"
>
    <button type="button" class="boq-topbar-btn sm:w-auto sm:gap-2 sm:px-3" @click="show()" title="{{ __('Search everywhere (Ctrl+K)') }}" aria-haspopup="dialog">
        <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
        <span class="hidden text-sm text-slate-500 md:inline">{{ __('Search') }}</span>
        <kbd class="hidden rounded border border-slate-200 px-1.5 text-[10px] font-medium text-slate-400 lg:inline">Ctrl K</kbd>
        <span class="sr-only md:hidden">{{ __('Search') }}</span>
    </button>

    <template x-teleport="body">
        <div x-show="open" x-cloak class="fixed inset-0 z-[80] flex items-start justify-center bg-slate-900/40 p-4 pt-[10vh]"
            x-on:keydown.escape.stop="hide()" @click.self="hide()" role="dialog" aria-modal="true" aria-label="{{ __('Search everywhere') }}">
            <div class="w-full max-w-xl overflow-hidden rounded-xl bg-white shadow-2xl ring-1 ring-slate-200" x-show="open" x-transition>
                <div class="flex items-center gap-3 border-b border-slate-200 px-4">
                    <i class="fas fa-magnifying-glass text-slate-400" aria-hidden="true"></i>
                    <input x-ref="input" type="search" wire:model.live.debounce.250ms="query" autocomplete="off"
                        class="h-12 w-full border-0 bg-transparent text-sm focus:outline-none focus:ring-0"
                        placeholder="{{ __('Search projects, BOQs, prices and pages…') }}"
                        x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="go()"
                        x-on:input="active = -1" aria-controls="global-search-results">
                    <i class="fas fa-spinner fa-spin text-slate-400" wire:loading wire:target="query" aria-hidden="true"></i>
                    <button type="button" class="text-xs text-slate-400 hover:text-slate-600" @click="hide()">Esc</button>
                </div>

                <div id="global-search-results" x-ref="list" class="max-h-[60vh] overflow-y-auto py-2">
                    @php($sections = $recent !== [] ? [['label' => __('Recently opened'), 'results' => $recent]] : $groups)
                    @forelse($sections as $group)
                        <p class="px-4 pb-1 pt-3 text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $group['label'] }}</p>
                        <ul>
                            @foreach($group['results'] as $result)
                                <li wire:key="gs-{{ md5($result['url']) }}">
                                    <a href="{{ $result['url'] }}" data-search-result
                                        class="flex items-center gap-3 px-4 py-2 text-sm hover:bg-slate-50"
                                        :class="results().indexOf($el) === active ? 'bg-slate-100' : ''">
                                        <i class="fas {{ $result['icon'] }} w-4 text-center text-slate-400" aria-hidden="true"></i>
                                        <span class="min-w-0">
                                            <span class="block truncate font-medium text-slate-900">{{ $result['label'] }}</span>
                                            @if($result['sublabel'])
                                                <span class="block truncate text-xs text-slate-500">{{ $result['sublabel'] }}</span>
                                            @endif
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @empty
                        <p class="px-4 py-6 text-center text-sm text-slate-500">
                            @if(mb_strlen(trim($query)) >= 2)
                                {{ __('Nothing found for ":query".', ['query' => trim($query)]) }}
                            @elseif(trim($query) === '')
                                {{ __('Type a project, BOQ, material or page name.') }}
                            @else
                                {{ __('Keep typing…') }}
                            @endif
                        </p>
                    @endforelse
                </div>

                <div class="flex flex-wrap gap-x-4 gap-y-1 border-t border-slate-100 px-4 py-2 text-[11px] text-slate-400">
                    <span><kbd>↑</kbd> <kbd>↓</kbd> {{ __('to move') }}</span>
                    <span><kbd>Enter</kbd> {{ __('to open') }}</span>
                    <span><kbd>/</kbd> {{ __('or') }} <kbd>Ctrl K</kbd> {{ __('to search from any page') }}</span>
                </div>
            </div>
        </div>
    </template>
</div>
