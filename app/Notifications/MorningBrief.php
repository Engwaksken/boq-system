<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The morning email: the user's Today list, each line linking to where it is resolved. */
class MorningBrief extends Notification
{
    use Queueable;

    /**
     * @param  list<array{title: string, reason: string, count: int, url: string, severity: string}>  $entries
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $entries,
        public readonly string $dashboardUrl,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $firstName = strtok(trim((string) $notifiable->name), ' ') ?: $notifiable->name;
        $mail = (new MailMessage)
            ->subject(__('Today: :summary', ['summary' => rtrim($this->summary, '.')]))
            ->greeting(__('Good morning :name,', ['name' => $firstName]))
            ->line(__('Here is what needs your attention today.'));

        foreach ($this->entries as $entry) {
            $prefix = $entry['severity'] === 'blocking' ? '🔴 ' : ($entry['severity'] === 'warning' ? '🟠 ' : '🔵 ');
            $mail->line($prefix.'**'.$entry['title'].' ('.$entry['count'].')** — '.$entry['reason'].' ['.__('Open').']('.$entry['url'].')');
        }

        return $mail->action(__('Open my Today list'), $this->dashboardUrl)
            ->line(__('You get this only on days with something to do. Turn it off in Profile > Notifications > Morning brief.'));
    }
}
