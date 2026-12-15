<?php

namespace App\Notifications;

use App\Models\AccountInvitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation link, mailed to the invited address. The token exists only here and in the
 * mail: the database holds its hash.
 */
class AccountInvitationNotification extends Notification
{
    public function __construct(private readonly AccountInvitation $invitation, private readonly string $token) {}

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
            ->subject(__('You are invited to :account', ['account' => $this->invitation->account->name]))
            ->line(__(':inviter invites you to the hosting account :account as :role.', [
                'inviter' => $this->invitation->inviter?->name ?? __('An administrator'),
                'account' => $this->invitation->account->name,
                'role' => $this->invitation->role->name,
            ]))
            ->action(__('See the invitation'), route('invitations.show', $this->token))
            ->line(__('The link works once, until :date. Nothing happens unless you accept it; if you did not expect this, ignore this mail.', [
                'date' => $this->invitation->expires_at->toFormattedDateString(),
            ]));
    }
}
