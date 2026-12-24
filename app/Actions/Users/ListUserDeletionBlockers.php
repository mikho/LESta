<?php

namespace App\Actions\Users;

use App\Contracts\OperationSigner;
use App\Exceptions\OperationSignerUnavailableException;
use App\Models\Membership;
use App\Models\User;
use App\Support\Base64Url;

/**
 * Why a user cannot delete their own login yet. Deleting it removes its memberships, so the
 * last owner of an account (or the last full administrator) would leave something nobody
 * can manage or delete. It also removes its passkeys without DeletePasskeyOffSigner, so one the
 * operation signer still accepts would stay there, out of sight of every page of the panel.
 */
class ListUserDeletionBlockers
{
    public function __construct(private readonly OperationSigner $signer) {}

    /**
     * @return list<string>
     */
    public function handle(User $user): array
    {
        $blockers = [];

        $ownedAccounts = $user->memberships()
            ->whereNotNull('account_id')
            ->whereHas('role', fn ($query) => $query->where('name', 'owner'))
            ->with('account')
            ->get();

        foreach ($ownedAccounts as $membership) {
            $otherOwners = Membership::query()
                ->where('account_id', $membership->account_id)
                ->where('user_id', '!=', $user->getKey())
                ->whereHas('role', fn ($query) => $query->where('name', 'owner'))
                ->exists();

            if (! $otherOwners) {
                $blockers[] = __('You are the only owner of :account. Invite another owner, or ask an administrator to delete the account first.', [
                    'account' => $membership->account->name,
                ]);
            }
        }

        if ($user->isProviderAdmin()) {
            $otherAdmins = Membership::query()
                ->whereNull('account_id')
                ->where('user_id', '!=', $user->getKey())
                ->whereHas('role', fn ($query) => $query->where('name', 'provider_admin'))
                ->exists();

            if (! $otherAdmins) {
                $blockers[] = __('You are the only full administrator. Make someone else an administrator first.');
            }
        }

        $signerBlocker = $this->signerPasskeyBlocker($user);

        if ($signerBlocker !== null) {
            $blockers[] = $signerBlocker;
        }

        return $blockers;
    }

    private function signerPasskeyBlocker(User $user): ?string
    {
        $credentialIds = $user->passkeys()->pluck('credential_id');

        if ($credentialIds->isEmpty()) {
            return null;
        }

        try {
            $listed = array_column($this->signer->passkeys(), 'credential_id');
        } catch (OperationSignerUnavailableException) {
            return __('The operation signer is not reachable, so your passkeys cannot be checked against its list. Try again once it runs.');
        }

        $stillListed = $credentialIds->contains(fn (string $credentialId): bool => in_array(bin2hex((string) Base64Url::decode($credentialId)), $listed, true));

        return $stillListed
            ? __('The operation signer still accepts one of your passkeys. Remove it from the signer on the Security page first.')
            : null;
    }
}
