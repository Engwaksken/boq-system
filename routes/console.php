<?php

use App\Models\SiteSetting;
use App\Support\Regional;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Settings are read while this file loads (before a fresh test database is
// migrated), so fall back to defaults whenever the table is not ready yet.
$setting = static function (string $key, mixed $default = null): mixed {
    try {
        return Schema::hasTable('site_settings') ? SiteSetting::get($key, $default) : $default;
    } catch (\Throwable) {
        return $default;
    }
};

// Market location and timezone come from Admin > Settings (App\Support\Regional).
$hardwareScanTime = (string) $setting('hardware_auto_scan_time', '06:00');
if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $hardwareScanTime)) {
    $hardwareScanTime = '06:00';
}

$hardwareScanLimit = max(1, min(20, (int) $setting('hardware_auto_scan_limit', 3)));

Schedule::command('hardware:fetch-daily --limit='.$hardwareScanLimit)
    ->dailyAt($hardwareScanTime)
    ->timezone(Regional::timezone())
    ->when(fn (): bool => (bool) $setting('hardware_auto_scan_enabled', true))
    ->withoutOverlapping();

// Works on hosting without a supervisor-managed worker: the per-minute cron drains
// the queue (BOQ generation, pricing jobs). With a permanent worker running
// (deploy/supervisor, deploy/systemd), set QUEUE_SCHEDULED_WORKER=false so the two
// do not compete; jobs then start within seconds instead of up to a minute.
if (config('boqs.scheduled_queue_worker', true)) {
    Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')
        ->everyMinute()
        ->withoutOverlapping()
        ->runInBackground();
}

Schedule::command('subscriptions:expire')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('subscriptions:remind')
    ->dailyAt('08:00')
    ->timezone(App\Support\Regional::timezone())
    ->withoutOverlapping();

// Email digests for users who chose hourly, daily or weekly notifications.
Schedule::command('notifications:digest hourly')->hourly()->withoutOverlapping();
Schedule::command('notifications:digest daily')
    ->dailyAt('08:00')
    ->timezone(App\Support\Regional::timezone())
    ->withoutOverlapping();
Schedule::command('notifications:digest weekly')
    ->weeklyOn(1, '08:00')
    ->timezone(App\Support\Regional::timezone())
    ->withoutOverlapping();

// Morning brief: runs hourly and sends to users for whom it is now the brief hour
// (config/messaging.php, default 07:00) in their own timezone.
Schedule::command('notifications:morning')->hourlyAt(0)->withoutOverlapping();

// Nudge owners and assigned members before (and after) a project deadline.
Schedule::command('projects:remind')
    ->dailyAt('08:00')
    ->timezone(App\Support\Regional::timezone())
    ->withoutOverlapping();

Schedule::command('payments:reconcile')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Warn admins before AI provider credit runs out or expires.
Schedule::command('ai:check-credit')->dailyAt('07:00')->withoutOverlapping();
