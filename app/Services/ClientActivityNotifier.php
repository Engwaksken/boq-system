<?php

namespace App\Services;

use App\Models\Boq;
use App\Models\User;
use Throwable;

/**
 * Tells a BOQ's owner what the client did with what they were sent: opened the
 * signing page, opened the shared PDF, or signed. Delivered like other BOQ events
 * (in-app and email, per the owner's notification preferences), at most once per
 * link or per day so repeated opens do not flood anyone.
 */
class ClientActivityNotifier
{
    public function __construct(private NotificationDispatcher $dispatcher) {}

    public function signingPageOpened(Boq $boq, int $requestId): void
    {
        $this->send($boq, 'boq_client_opened', 'boq-sign-opened:'.$requestId,
            fn (string $locale) => [__('Client opened the BOQ', [], $locale),
                __('Your client opened the signing link for ":boq".', ['boq' => $boq->name], $locale)]);
    }

    public function sharedPdfOpened(Boq $boq): void
    {
        $this->send($boq, 'boq_pdf_opened', 'boq-pdf-opened:'.$boq->id.':'.now()->toDateString(),
            fn (string $locale) => [__('Shared BOQ opened', [], $locale),
                __('Someone opened the shared PDF of ":boq".', ['boq' => $boq->name], $locale)]);
    }

    public function signed(Boq $boq, string $signerName, int $signatureId, ?int $actorId = null): void
    {
        $this->send($boq, 'boq_signed', 'boq-signed:'.$signatureId,
            fn (string $locale) => [__('BOQ signed by the client', [], $locale),
                __(':name signed ":boq".', ['name' => $signerName, 'boq' => $boq->name], $locale)],
            ['boq_signature_id' => $signatureId], $actorId);
    }

    /** @param callable(string): array{0: string, 1: string} $text */
    private function send(Boq $boq, string $type, string $dedupeKey, callable $text, array $data = [], ?int $actorId = null): void
    {
        try {
            $ownerId = $boq->owner_id ?? $boq->project?->user_id;
            $owner = $ownerId ? User::find($ownerId) : null;

            if ($owner === null || $owner->id === $actorId || ! $owner->is_active) {
                return;
            }

            [$title, $message] = $text($owner->locale ?: (string) config('app.locale'));
            $url = route('boqs.show', $boq);

            $this->dispatcher->notify($owner, 'boq_changes', $type, $title, $message,
                ['boq_id' => $boq->id, 'url' => $url] + $data, $url, $dedupeKey);
        } catch (Throwable $e) {
            // The client's page must load whatever happens to the notification.
            report($e);
        }
    }
}
