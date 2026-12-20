<?php

namespace App\Console\Commands;

use App\Models\NotificationDelivery;
use App\Models\User;
use App\Notifications\MorningBrief;
use App\Services\Messaging\TextMessenger;
use App\Services\TodayQueue;
use App\Support\Regional;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends each user their Today list in the morning, by email and, when they opted
 * in and gave a phone number, by SMS or WhatsApp. Runs hourly and picks the users
 * for whom it is now the brief hour in their own timezone, so everyone gets it at
 * about 7:00 local time. Nothing is sent on a day with nothing to do, and each
 * user gets at most one brief per local day.
 */
class SendMorningBrief extends Command
{
    protected $signature = 'notifications:morning
        {--now : Send to every opted-in user now, whatever their local time}
        {--user= : Only this user id}
        {--dry-run : List who would get a brief without sending}';

    protected $description = 'Send the morning brief (Today list) by email, SMS or WhatsApp';

    /** Most entries listed in one brief. */
    private const MAX_ENTRIES = 6;

    public function handle(TodayQueue $queue, TextMessenger $messenger): int
    {
        $briefHour = (int) Str::before((string) config('messaging.morning_brief_time', '07:00'), ':');
        $days = (array) config('messaging.morning_brief_days', [1, 2, 3, 4, 5, 6]);
        $sent = 0;
        $previousLocale = App::getLocale();

        User::query()
            ->where('is_active', true)
            ->when($this->option('user'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')
            ->chunkById(200, function ($users) use ($queue, $messenger, $briefHour, $days, &$sent) {
                foreach ($users as $user) {
                    $local = CarbonImmutable::now($this->timezoneFor($user));
                    if (! $this->option('now') && ($local->hour !== $briefHour || ! in_array($local->dayOfWeekIso, $days, true))) {
                        continue;
                    }

                    $channels = $this->channelsFor($user, $messenger);
                    if ($channels === []) {
                        continue;
                    }

                    try {
                        if ($this->sendTo($user, $channels, $local, $queue, $messenger)) {
                            $sent++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $this->warn("User {$user->id}: {$e->getMessage()}");
                    }
                }
            });

        App::setLocale($previousLocale);
        Auth::forgetUser();
        $this->info(($this->option('dry-run') ? 'Would send' : 'Sent')." {$sent} morning brief(s).");

        return self::SUCCESS;
    }

    /** @param list<string> $channels */
    private function sendTo(User $user, array $channels, CarbonImmutable $local, TodayQueue $queue, TextMessenger $messenger): bool
    {
        // The queue checks the signed-in user's permissions for quick actions.
        Auth::setUser($user);
        App::setLocale($user->locale ?: config('app.locale'));

        $entries = $queue->for($user);
        $summary = $queue->summary($entries)
            ?? trans_choice(':count item needs attention.|:count items need attention.', $entries->count(), ['count' => $entries->count()]);

        if ($entries->isEmpty()) {
            return false;
        }

        if ($this->option('dry-run')) {
            $this->line("{$user->id} {$user->email} [".implode(', ', $channels)."] {$summary}");

            return true;
        }

        $delivery = NotificationDelivery::createOrFirst(
            ['user_id' => $user->id, 'dedupe_key' => 'morning-brief:'.$local->toDateString()],
            ['sent_at' => now()],
        );
        if (! $delivery->wasRecentlyCreated) {
            return false;
        }

        $dashboard = route('dashboard');
        $firstName = Str::before(trim((string) $user->name), ' ') ?: (string) $user->name;
        $appName = (string) (\App\Models\SiteSetting::get('system_name', config('app.name')) ?: config('app.name'));

        foreach ($channels as $channel) {
            try {
                match ($channel) {
                    'email' => $user->notify(new MorningBrief($summary, $entries->take(self::MAX_ENTRIES)->map(fn (array $entry) => [
                        'title' => $entry['title'], 'reason' => $entry['reason'], 'count' => $entry['count'],
                        'url' => $entry['url'], 'severity' => $entry['severity'],
                    ])->values()->all(), $dashboard)),
                    // One SMS segment where possible: name, summary, link.
                    'sms' => $messenger->sms((string) $user->phone, Str::limit("{$appName}: {$summary}", 120, '…').' '.$dashboard),
                    'whatsapp' => $messenger->whatsappTemplate((string) $user->phone,
                        (string) config('messaging.whatsapp.morning_brief_template'), [$firstName, $summary.' '.$dashboard]),
                };
            } catch (Throwable $e) {
                // One failed channel must not stop the others.
                report($e);
                $this->warn("User {$user->id} ({$channel}): {$e->getMessage()}");
            }
        }

        return true;
    }

    /** @return list<string> */
    private function channelsFor(User $user, TextMessenger $messenger): array
    {
        $prefs = $user->notificationPreferences();
        $hasPhone = TextMessenger::normalise($user->phone) !== null;

        return array_values(array_filter([
            ($prefs['email_morning_brief'] ?? false) && $user->email_verified_at !== null ? 'email' : null,
            ($prefs['sms_morning_brief'] ?? false) && $hasPhone && $messenger->enabled('sms') ? 'sms' : null,
            ($prefs['whatsapp_morning_brief'] ?? false) && $hasPhone && $messenger->enabled('whatsapp') ? 'whatsapp' : null,
        ]));
    }

    private function timezoneFor(User $user): string
    {
        return $user->timezone && in_array($user->timezone, timezone_identifiers_list(), true)
            ? $user->timezone
            : Regional::timezone();
    }
}
