<?php

namespace App\Services\Messaging;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends short text messages by SMS (Africa's Talking) or WhatsApp (Meta Cloud API).
 * With the "log" driver nothing leaves the server: the message is logged instead.
 * Failures throw, so callers decide whether to report and carry on.
 */
class TextMessenger
{
    /** Whether the channel ("sms" or "whatsapp") is set up to really send. */
    public function enabled(string $channel): bool
    {
        return match ($channel) {
            'sms' => config('messaging.sms_driver') === 'africastalking'
                && filled(config('messaging.africastalking.username')) && filled(config('messaging.africastalking.api_key')),
            'whatsapp' => config('messaging.whatsapp_driver') === 'whatsapp'
                && filled(config('messaging.whatsapp.token')) && filled(config('messaging.whatsapp.phone_number_id')),
            default => false,
        };
    }

    /** International format without "+", e.g. 0772 123 456 -> 256772123456; null when unusable. */
    public static function normalise(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (str_starts_with(trim((string) $phone), '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = config('messaging.default_country_code', '256').substr($digits, 1);
        }

        return strlen($digits) >= 9 && strlen($digits) <= 15 ? $digits : null;
    }

    public function sms(string $phone, string $message): void
    {
        $to = self::normalise($phone) ?? throw new RuntimeException('Invalid phone number.');

        if (config('messaging.sms_driver') !== 'africastalking') {
            Log::info('SMS (log driver)', ['to' => $to, 'message' => $message]);

            return;
        }

        $config = config('messaging.africastalking');
        $response = Http::asForm()->acceptJson()->timeout(15)
            ->withHeaders(['apiKey' => (string) $config['api_key']])
            ->post($config['endpoint'], array_filter([
                'username' => $config['username'],
                'to' => '+'.$to,
                'message' => $message,
                'from' => $config['from'] ?: null,
            ]));

        $status = $response->json('SMSMessageData.Recipients.0.status');
        if (! $response->successful() || ($status !== null && $status !== 'Success')) {
            throw new RuntimeException('SMS not sent: '.($status ?? $response->status()));
        }
    }

    /**
     * WhatsApp template message. Business-initiated messages must use a template
     * approved in Meta Business Manager; $parameters fill its body {{1}}, {{2}}...
     *
     * @param  list<string>  $parameters
     */
    public function whatsappTemplate(string $phone, string $template, array $parameters): void
    {
        $to = self::normalise($phone) ?? throw new RuntimeException('Invalid phone number.');

        if (config('messaging.whatsapp_driver') !== 'whatsapp') {
            Log::info('WhatsApp (log driver)', ['to' => $to, 'template' => $template, 'parameters' => $parameters]);

            return;
        }

        $config = config('messaging.whatsapp');
        $response = Http::withToken((string) $config['token'])->acceptJson()->timeout(15)
            ->post(sprintf('https://graph.facebook.com/%s/%s/messages', $config['api_version'], $config['phone_number_id']), [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'template',
                'template' => [
                    'name' => $template,
                    'language' => ['code' => $config['template_language']],
                    'components' => [[
                        'type' => 'body',
                        // WhatsApp rejects parameters with new lines or long runs of spaces.
                        'parameters' => array_map(fn (string $text) => ['type' => 'text', 'text' => mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 1000)], $parameters),
                    ]],
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp message not sent: '.($response->json('error.message') ?? $response->status()));
        }
    }
}
