<div id="follow-ups">
    <x-ui.card :title="__('Follow-ups')" icon="fa-list-check" :subtitle="trans_choice(':count open|:count open', $open->count(), ['count' => $open->count()])" :padded="false">
        @if($canManage)
            <x-slot:actions>
                <x-ui.button variant="secondary" icon="fa-plus" wire:click="openForm">{{ __('Add follow-up') }}</x-ui.button>
            </x-slot:actions>
        @endif

        @if($open->isEmpty())
            <x-ui.empty-state icon="fa-circle-check" :title="__('No open follow-ups.')" :description="__('Assign tasks with an owner and due date so nothing is missed.')" />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach($open as $followUp)
                    <li class="flex items-start gap-3 px-5 py-3" wire:key="follow-up-{{ $followUp->id }}">
                        @if($followUp->canBeUpdatedBy(auth()->user()))
                            <input type="checkbox" class="boq-checkbox mt-1" wire:click="toggleDone({{ $followUp->id }})" aria-label="{{ __('Mark :title done', ['title' => $followUp->title]) }}">
                        @endif
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-900">{{ $followUp->title }}</p>
                            @if($followUp->notes)
                                <p class="mt-0.5 whitespace-pre-line text-xs text-slate-600">{{ $followUp->notes }}</p>
                            @endif
                            <p class="mt-1 flex flex-wrap gap-3 text-xs text-slate-500">
                                <span><i class="fas fa-user" aria-hidden="true"></i> {{ $followUp->assignee?->name ?? __('Unassigned') }}</span>
                                @if($followUp->due_date)
                                    <span @class(['font-semibold text-red-600' => $followUp->isOverdue()])>
                                        <i class="fas fa-calendar" aria-hidden="true"></i>
                                        {{ \App\Support\Format::date($followUp->due_date) }}
                                        @if($followUp->isOverdue()) ({{ __('overdue') }}) @endif
                                    </span>
                                @endif
                                @if($followUp->boq)
                                    <a href="{{ route('boqs.show', $followUp->boq_id) }}" class="boq-table-link"><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i> {{ $followUp->boq->name }}</a>
                                @endif
                                <span>{{ __('Added by :name', ['name' => $followUp->creator?->name ?? __('a former member')]) }}</span>
                            </p>
                        </div>
                        @if($canManage || auth()->id() === $followUp->created_by)
                            <button type="button" class="boq-btn-ghost" wire:click="editFollowUp({{ $followUp->id }})" title="{{ __('Reassign or reschedule') }}">
                                <i class="fas fa-pen" aria-hidden="true"></i><span class="sr-only">{{ __('Reassign or reschedule') }}</span>
                            </button>
                            <button type="button" class="boq-btn-ghost" wire:click="delete({{ $followUp->id }})" wire:confirm="{{ __('Delete this follow-up?') }}" title="{{ __('Delete') }}">
                                <i class="fas fa-trash" aria-hidden="true"></i><span class="sr-only">{{ __('Delete') }}</span>
                            </button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($done->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <button type="button" class="boq-link-button" wire:click="$toggle('showDone')" aria-expanded="{{ $showDone ? 'true' : 'false' }}">
                    {{ trans_choice(':count completed|:count completed', $done->count(), ['count' => $done->count()]) }}
                </button>
                @if($showDone)
                    <ul class="mt-2 grid gap-2">
                        @foreach($done as $followUp)
                            <li class="flex items-start gap-3 text-sm text-slate-500" wire:key="follow-up-done-{{ $followUp->id }}">
                                @if($followUp->canBeUpdatedBy(auth()->user()))
                                    <input type="checkbox" checked class="boq-checkbox mt-1" wire:click="toggleDone({{ $followUp->id }})" aria-label="{{ __('Reopen :title', ['title' => $followUp->title]) }}">
                                @endif
                                <span>
                                    <span class="line-through">{{ $followUp->title }}</span>
                                    <span class="block text-xs">{{ __('Done by :name on :date', ['name' => $followUp->completer?->name ?? '—', 'date' => \App\Support\Format::date($followUp->completed_at)]) }}</span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </x-ui.card>

    @if($showForm)
        <x-ui.modal wire:key="follow-up-form" id="follow-up-form" :title="$editingId ? __('Edit follow-up') : __('Add follow-up')" icon="fa-list-check" size="sm" close="$set('showForm', false)" submit="save">
            <div class="grid gap-4">
                <x-ui.field :label="__('Task')" for="follow-up-title" error="form.title" required>
                    <input id="follow-up-title" type="text" wire:model="form.title" maxlength="255" required autofocus class="boq-field @error('form.title') has-error @enderror" placeholder="{{ __('e.g. Confirm steel prices with supplier') }}">
                </x-ui.field>
                <x-ui.field :label="__('Owner')" for="follow-up-owner" error="form.assigned_to" required>
                    <select id="follow-up-owner" wire:model="form.assigned_to" required class="boq-field @error('form.assigned_to') has-error @enderror">
                        @foreach($assignable as $member)
                            <option value="{{ $member->id }}">{{ $member->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field :label="__('Due date')" for="follow-up-due" error="form.due_date">
                    <input id="follow-up-due" type="date" wire:model="form.due_date" class="boq-field @error('form.due_date') has-error @enderror">
                </x-ui.field>
                @if($boqs->isNotEmpty())
                    <x-ui.field :label="__('About BOQ')" for="follow-up-boq" error="form.boq_id">
                        <select id="follow-up-boq" wire:model="form.boq_id" class="boq-field">
                            <option value="">{{ __('Whole project') }}</option>
                            @foreach($boqs as $boq)
                                <option value="{{ $boq->id }}">{{ $boq->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                @endif
                <x-ui.field :label="__('Notes')" for="follow-up-notes" error="form.notes">
                    <textarea id="follow-up-notes" wire:model="form.notes" rows="3" maxlength="2000" class="boq-field boq-textarea"></textarea>
                </x-ui.field>
            </div>
            <x-slot:footer>
                <x-ui.button variant="secondary" wire:click="$set('showForm', false)">{{ __('Cancel') }}</x-ui.button>
                <x-ui.button type="submit" icon="fa-check" loading="save">{{ $editingId ? __('Save changes') : __('Add follow-up') }}</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    @endif
</div>
