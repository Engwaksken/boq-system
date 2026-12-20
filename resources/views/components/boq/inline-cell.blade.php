{{--
    One editable cell of the BOQ items table. Click, Enter or F2 to edit; Enter saves
    and moves down, Shift+Enter up, Tab / Shift+Tab right / left, Esc cancels.
    The current value and row version are read from data attributes when editing
    starts, so they are always the latest after Livewire updates the row.
--}}
@props([
    'item',
    'field',
    'value' => null,       // the value as it is edited (already in the user's number format)
    'editable' => false,
    'numeric' => false,
    'multiline' => false,
    'label' => '',
])

@if(! $editable)
    <td {{ $attributes->class([$numeric ? 'is-numeric' : '']) }}>{{ $slot }}</td>
@else
    <td
        {{ $attributes->class(['boq-inline-cell', $numeric ? 'is-numeric' : '']) }}
        data-inline-cell
        data-inline-field="{{ $field }}"
        data-value="{{ $value }}"
        data-version="{{ $item->updated_at?->toIso8601String() }}"
        x-data="{
            editing: false,
            saving: false,
            error: null,
            draft: '',
            start() {
                if (this.editing) { return; }
                this.draft = this.$root.dataset.value ?? '';
                this.error = null;
                this.editing = true;
                this.$nextTick(() => { this.$refs.input.focus(); this.$refs.input.select?.(); });
            },
            cancel() {
                this.editing = false;
                this.error = null;
                this.$nextTick(() => this.$refs.display?.focus());
            },
            async save(move = null) {
                if (this.saving) { return; }
                if (this.draft === (this.$root.dataset.value ?? '')) {
                    this.editing = false;
                    if (move) { this.go(move); }
                    return;
                }
                this.saving = true;
                this.error = null;
                let result = null;
                try {
                    result = await $wire.saveInline({{ $item->id }}, @js($field), this.draft, this.$root.dataset.version || null);
                } catch (e) {
                    result = { ok: false, message: @js(__('Not saved. Check your connection and try again.')) };
                }
                this.saving = false;
                if (result && result.ok) {
                    this.editing = false;
                    if (move) { this.$nextTick(() => this.go(move)); }
                } else if (result && result.review) {
                    this.editing = false;
                } else {
                    this.error = (result && result.message) || @js(__('Not saved.'));
                    this.$nextTick(() => this.$refs.input?.focus());
                }
            },
            go(direction) {
                const row = this.$root.closest('tr');
                const field = this.$root.dataset.inlineField;
                let target = null;
                if (direction === 'down' || direction === 'up') {
                    let sibling = direction === 'down' ? row.nextElementSibling : row.previousElementSibling;
                    while (sibling && ! target) {
                        target = sibling.querySelector(`[data-inline-cell][data-inline-field='${field}']`);
                        sibling = direction === 'down' ? sibling.nextElementSibling : sibling.previousElementSibling;
                    }
                } else {
                    const cells = [...row.closest('tbody').querySelectorAll('[data-inline-cell]')];
                    target = cells[cells.indexOf(this.$root) + (direction === 'right' ? 1 : -1)] ?? null;
                }
                target?.dispatchEvent(new CustomEvent('inline-edit'));
            },
        }"
        x-on:inline-edit="start()"
    >
        <div x-show="! editing" x-ref="display" tabindex="0" role="button"
            class="boq-inline-display"
            title="{{ __('Click to edit') }}"
            aria-label="{{ __('Edit :field', ['field' => $label]) }}"
            x-on:click="start()" x-on:keydown.enter.prevent="start()" x-on:keydown.f2.prevent="start()">
            {{ $slot }}
        </div>

        <div x-show="editing" x-cloak class="boq-inline-editor">
            @if($multiline)
                <textarea x-ref="input" x-model="draft" rows="3" :disabled="saving"
                    class="boq-field boq-inline-input min-w-[14rem]" aria-label="{{ $label }}"
                    x-on:keydown.enter.prevent.exact="save('down')"
                    x-on:keydown.shift.enter.prevent="save('up')"
                    x-on:keydown.tab.prevent.exact="save('right')"
                    x-on:keydown.shift.tab.prevent="save('left')"
                    x-on:keydown.escape.prevent.stop="cancel()"
                    x-on:blur="if (editing && ! saving) save()"></textarea>
            @else
                <input x-ref="input" x-model="draft" type="text" :disabled="saving"
                    @if($numeric) inputmode="decimal" @endif
                    class="boq-field boq-inline-input {{ $numeric ? 'w-28 text-right' : 'w-32' }}" aria-label="{{ $label }}"
                    x-on:keydown.enter.prevent.exact="save('down')"
                    x-on:keydown.shift.enter.prevent="save('up')"
                    x-on:keydown.tab.prevent.exact="save('right')"
                    x-on:keydown.shift.tab.prevent="save('left')"
                    x-on:keydown.escape.prevent.stop="cancel()"
                    x-on:blur="if (editing && ! saving) save()">
            @endif
            <p x-show="saving" class="mt-1 text-[11px] text-slate-400"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> {{ __('Saving…') }}</p>
            <p x-show="error" x-text="error" class="mt-1 max-w-[16rem] whitespace-normal text-left text-[11px] text-red-600" role="alert"></p>
        </div>
    </td>
@endif
