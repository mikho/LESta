<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a user that their password, address or second factor changed, so a change someone else
 * made does not go unnoticed. Carries no link to act on: a mail that asks for a click is what a
 * phishing mail looks like.
 */
class SecurityAlertNotification extends Notification
{
    public function __construct(private readonly string $change) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('A security change on your :app login', ['app' => config('app.name')]))
            ->line($this->change)
            ->line(__('When: :time (UTC). From: :ip.', ['time' => now()->utc()->format('Y-m-d H:i'), 'ip' => request()->ip() ?? __('unknown')]))
            ->line(__('If this was you, there is nothing to do. If it was not, sign in to the panel yourself (do not follow a link in a mail), change your password and contact your provider.'));
    }
}
