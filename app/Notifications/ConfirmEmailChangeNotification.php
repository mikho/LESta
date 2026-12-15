<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Mailed to the new address a user asked to change to. The address becomes theirs only when the
 * signed link is opened while they are signed in; until then the old one stays.
 */
class ConfirmEmailChangeNotification extends Notification
{
    /** Minutes the link works. */
    public const int EXPIRE_MINUTES = 60;

    public function __construct(private readonly User $user) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute('profile.email.confirm', now()->addMinutes(self::EXPIRE_MINUTES), [
            'user' => $this->user->id,
            'hash' => sha1((string) $this->user->pending_email),
        ]);

        return (new MailMessage)
            ->subject(__('Confirm your new email address'))
            ->line(__(':name asked to use this address to sign in to :app.', ['name' => $this->user->name, 'app' => config('app.name')]))
            ->action(__('Confirm this address'), $url)
            ->line(__('The link works for :minutes minutes, while you are signed in. If you did not ask for this, ignore this mail: nothing changes.', ['minutes' => self::EXPIRE_MINUTES]));
    }
}
