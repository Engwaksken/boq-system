<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Lightweight error monitoring without a third-party service: emails the
 * address in ERROR_ALERT_EMAIL when an unexpected error is reported in
 * production, at most once per error type and place every 15 minutes.
 * Messages carry the error type, message and location only — no request data.
 */
final class ErrorAlerts
{
    /** Errors that are expected in normal use and never alert. */
    private const IGNORED = [
        \Illuminate\Validation\ValidationException::class,
        \Illuminate\Auth\AuthenticationException::class,
        \Illuminate\Auth\Access\AuthorizationException::class,
        \Symfony\Component\HttpKernel\Exception\HttpException::class,
        \Illuminate\Database\Eloquent\ModelNotFoundException::class,
        \Illuminate\Session\TokenMismatchException::class,
    ];

    public static function report(Throwable $e): void
    {
        $to = config('boqs.error_alert_email');
        if (! $to || ! app()->environment('production')) {
            return;
        }
        foreach (self::IGNORED as $class) {
            if ($e instanceof $class) {
                return;
            }
        }

        $fingerprint = 'error-alert:'.sha1($e::class.'|'.$e->getFile().'|'.$e->getLine());
        if (! Cache::add($fingerprint, true, now()->addMinutes(15))) {
            return; // already alerted recently
        }

        try {
            $body = implode("\n", [
                'An unexpected error was reported by '.config('app.name').' ('.config('app.url').').',
                '',
                'Type: '.$e::class,
                'Message: '.mb_substr($e->getMessage(), 0, 500),
                'Where: '.str_replace(base_path(), '', $e->getFile()).':'.$e->getLine(),
                'Time: '.now()->toDateTimeString(),
                '',
                'Further occurrences of this error are not emailed for 15 minutes. See storage/logs for details.',
            ]);
            Mail::raw($body, fn ($message) => $message->to($to)->subject('['.config('app.name').'] Error: '.class_basename($e)));
        } catch (Throwable) {
            // Alerting must never cause another failure.
        }
    }
}
