<?php

namespace App\Support;

use App\Models\AuditEvent;
use App\Models\User;
use App\Notifications\SecurityAlertNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * One place for what happens to a login: sign-ins, failures, and changes to the password, the
 * address and the second factor. Each gets an audit event about the user (the source address is
 * added by AuditEvent), and a change that could lock the owner out is also mailed to them.
 */
class SecurityLog
{
    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  string|null  $alert  What changed, as a sentence for the mail; null for no mail.
     * @param  string|null  $alertAddress  Where to mail it when not the user's current address.
     */
    public static function record(User $user, string $action, ?array $metadata = null, ?string $alert = null, ?string $alertAddress = null): void
    {
        AuditEvent::record($user, $action, $user, null, $metadata);

        if ($alert === null) {
            return;
        }

        // A mail server that is down must not undo or block the change itself.
        try {
            Notification::route('mail', $alertAddress ?? $user->email)->notify(new SecurityAlertNotification($alert));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
