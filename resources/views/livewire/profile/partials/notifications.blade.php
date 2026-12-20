<div
    class="max-w-2xl space-y-6"
    x-data="{ saved: false }"
    x-on:notification-preferences-saved.window="saved = true; setTimeout(() => saved = false, 2000)"
>
    <div class="boq-panel boq-panel-body">
        <div class="mb-4 flex items-start justify-between gap-3">
            <div>
                <h3 class="boq-section-title"><i class="fas fa-bell"></i> {{ __('Notification Preferences') }}</h3>
                <p class="boq-section-subtitle">{{ __('Choose how you want to be notified about important events. Changes save automatically.') }}</p>
            </div>
            <span x-show="saved" x-transition class="boq-badge boq-badge-success" role="status">
                <i class="fas fa-check"></i> {{ __('Saved') }}
            </span>
        </div>

        <div class="space-y-3">
            @foreach([
                'email_project_updates' => ['fa-envelope', __('Email'), __('Project updates'), __('Receive email when projects are updated')],
                'email_boq_changes' => ['fa-envelope', __('Email'), __('BOQ changes'), __('Get notified when BOQs are modified')],
                'email_price_alerts' => ['fa-envelope', __('Email'), __('Price alerts'), __('Alerts when hardware prices change significantly')],
                'email_expenses' => ['fa-envelope', __('Email'), __('Expenses'), __('Email when a teammate records spending on your projects')],
                'email_deadlines' => ['fa-envelope', __('Email'), __('Project deadlines'), __('Reminders before and after a project is due')],
                'in_app_project_updates' => ['fa-bell', __('In-app'), __('Project updates'), __('See project updates in the notification centre')],
                'in_app_boq_changes' => ['fa-bell', __('In-app'), __('BOQ changes'), __('See BOQ changes in the notification centre')],
                'in_app_price_alerts' => ['fa-bell', __('In-app'), __('Price alerts'), __('See hardware price changes in the notification centre')],
                'in_app_expenses' => ['fa-bell', __('In-app'), __('Expenses'), __('See spending recorded on your projects in the notification centre')],
                'in_app_deadlines' => ['fa-bell', __('In-app'), __('Project deadlines'), __('See deadline reminders in the notification centre')],
                'in_app_approvals' =>['fa-bell', __('In-app'), __('Approvals'), __('Notifications when items need your approval')],
            ] as $key => [$icon, $channel, $title, $description])
                <label for="pref-{{ $key }}" class="boq-toggle-row" wire:key="pref-{{ $key }}">
                    <span class="flex items-center gap-3">
                        <span class="boq-stat-icon"><i class="fas {{ $icon }}" aria-hidden="true"></i></span>
                        <span>
                            <span class="block font-semibold text-slate-900">{{ $title }} <span class="text-xs font-medium text-slate-400">· {{ $channel }}</span></span>
                            <span class="block text-sm text-slate-500">{{ $description }}</span>
                        </span>
                    </span>

                    <input
                        id="pref-{{ $key }}"
                        type="checkbox"
                        role="switch"
                        class="boq-switch"
                        wire:model.live="notificationPrefs.{{ $key }}"
                    >
                </label>
            @endforeach
        </div>
    </div>

    @php
        $messenger = app(\App\Services\Messaging\TextMessenger::class);
        $hasPhone = \App\Services\Messaging\TextMessenger::normalise(auth()->user()?->phone) !== null;
    @endphp
    <div class="boq-panel boq-panel-body">
        <h3 class="boq-section-title"><i class="fas fa-mug-hot"></i> {{ __('Morning brief') }}</h3>
        <p class="boq-section-subtitle mb-4">{{ __('Your Today list at :time, with a link to each item. Sent only on days with something to do.', ['time' => config('messaging.morning_brief_time', '07:00')]) }}</p>

        <div class="space-y-3">
            @foreach([
                'email_morning_brief' => ['fa-envelope', __('Email'), true, null],
                'sms_morning_brief' => ['fa-comment-sms', __('SMS'), $hasPhone && $messenger->enabled('sms'),
                    ! $hasPhone ? __('Add your phone number in Profile first.') : __('SMS is not set up on this system yet.')],
                'whatsapp_morning_brief' => ['fa-brands fa-whatsapp', __('WhatsApp'), $hasPhone && $messenger->enabled('whatsapp'),
                    ! $hasPhone ? __('Add your phone number in Profile first.') : __('WhatsApp is not set up on this system yet.')],
            ] as $key => [$icon, $channel, $available, $unavailableReason])
                <label for="pref-{{ $key }}" class="boq-toggle-row {{ $available ? '' : 'opacity-60' }}" wire:key="pref-{{ $key }}">
                    <span class="flex items-center gap-3">
                        <span class="boq-stat-icon"><i class="{{ str_contains($icon, 'fa-brands') ? $icon : 'fas '.$icon }}" aria-hidden="true"></i></span>
                        <span>
                            <span class="block font-semibold text-slate-900">{{ __('Morning brief') }} <span class="text-xs font-medium text-slate-400">· {{ $channel }}</span></span>
                            @unless($available)
                                <span class="block text-sm text-slate-500">{{ $unavailableReason }}</span>
                            @endunless
                        </span>
                    </span>
                    <input id="pref-{{ $key }}" type="checkbox" role="switch" class="boq-switch"
                        wire:model.live="notificationPrefs.{{ $key }}" @disabled(! $available)>
                </label>
            @endforeach
        </div>
    </div>

    <div class="boq-panel boq-panel-body">
        <h3 class="boq-section-title mb-3"><i class="fas fa-clock"></i> {{ __('Notification Frequency') }}</h3>

        <div class="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('Notification frequency') }}">
            @foreach([
                'immediate' => [__('Immediate'), __('As soon as something happens')],
                'hourly' => [__('Hourly digest'), __('One summary every hour')],
                'daily' => [__('Daily digest'), __('One summary each day')],
                'weekly' => [__('Weekly digest'), __('One summary each week')],
            ] as $value => [$label, $hint])
                <label class="boq-radio-card" wire:key="freq-{{ $value }}">
                    <input type="radio" value="{{ $value }}" wire:model.live="notificationPrefs.frequency">
                    <span>
                        <span class="block text-sm font-semibold text-slate-800">{{ $label }}</span>
                        <span class="block text-xs text-slate-500">{{ $hint }}</span>
                    </span>
                </label>
            @endforeach
        </div>
    </div>
</div>
