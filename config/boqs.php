<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Daily workflow
    |--------------------------------------------------------------------------
    |
    | deadline_warning_days: an active or draft project whose expected completion
    | date falls within this many days (today included) is flagged as due soon on
    | the dashboard, the project list and the project deadline badge.
    |
    | price_change_days: how far back the dashboard looks for supplier price changes.
    |
    */

    'deadline_warning_days' => max(1, (int) env('BOQ_DEADLINE_WARNING_DAYS', 7)),

    'price_change_days' => 7,

    // A catalogue price with no validity date is flagged as stale after this many days.
    'price_stale_days' => max(1, (int) env('BOQ_PRICE_STALE_DAYS', 90)),

    /*
    | Operations
    |
    | error_alert_email: who is emailed about unexpected production errors.
    | clamav: optional virus scan of uploads through a ClamAV daemon (clamd).
    | When enabled, an infected file is refused; if the scanner cannot be
    | reached the upload is refused too when clamav.fail_closed is true.
    */
    'error_alert_email' => env('ERROR_ALERT_EMAIL'),

    'clamav' => [
        'enabled' => (bool) env('CLAMAV_ENABLED', false),
        'host' => env('CLAMAV_HOST', '127.0.0.1'),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
        'fail_closed' => (bool) env('CLAMAV_FAIL_CLOSED', false),
    ],


    /*
    | Background work (AI pricing, imports, emails) runs on the queue.
    | true: the scheduler starts a worker every minute that stops when the queue is
    | empty (works on shared hosting, but jobs can wait up to a minute to start).
    | false: you run a permanent worker (deploy/supervisor/boq-worker.conf or
    | deploy/systemd/boq-worker.service), so jobs start within seconds.
    */
    'scheduled_queue_worker' => (bool) env('QUEUE_SCHEDULED_WORKER', true),

];
