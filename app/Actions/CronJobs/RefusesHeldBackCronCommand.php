<?php

namespace App\Actions\CronJobs;

use App\Actions\Accounts\ResolvesSuspensionAuthority;
use App\Models\Account;
use App\Models\CronJob;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * A cron job the provider or reseller suspended would run again as a second job with the same
 * command, so an actor who could not lift that suspension cannot give another job of the account
 * its command (audit A-07).
 */
class RefusesHeldBackCronCommand
{
    public function assertAllowed(User $actor, Account $account, string $command, ?CronJob $except = null): void
    {
        $heldBack = $account->cronJobs()
            ->where('command', $command)
            ->whereNotNull('suspended_at')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->get()
            ->contains(fn (CronJob $suspended): bool => ! app(ResolvesSuspensionAuthority::class)->mayLiftResource($actor, $account, $suspended->suspension_source));

        if ($heldBack) {
            throw ValidationException::withMessages(['command' => __('A cron job with this command is suspended by your provider.')]);
        }
    }
}
