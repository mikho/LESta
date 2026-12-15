<?php

namespace App\Actions\Mail;

use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Actions\Provisioning\ResolvesMailCapableNode;
use App\Enums\ProvisioningVerb;
use App\Models\AuditEvent;
use App\Models\MailDomain;
use App\Models\User;
use App\Services\Dns\PublicTxtLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Proof of control for a mail domain. Until it is given the node never sees the domain as active
 * (MailDomain::toProvisioningPayload() sends it as suspended, which keeps it out of every mail
 * config file), so nobody receives mail for a name by typing it in first.
 */
class VerifyMailDomain
{
    public function __construct(private readonly PublicTxtLookup $lookup) {}

    /**
     * Look for the domain's TXT record and verify the domain when it is there.
     */
    public function check(MailDomain $mailDomain): bool
    {
        if ($mailDomain->isVerified()) {
            return true;
        }

        $values = $this->lookup->values($mailDomain->verificationRecordName()) ?? [];

        if (! in_array($mailDomain->verificationRecordValue(), array_map('trim', $values), true)) {
            return false;
        }

        $this->markVerified($mailDomain, null, 'dns');

        return true;
    }

    /**
     * Mark the domain verified and send it to its node. $method is "dns" for the TXT record and
     * "manual" for a provider's approval.
     */
    public function markVerified(MailDomain $mailDomain, ?User $actor, string $method): void
    {
        if ($mailDomain->isVerified()) {
            return;
        }

        DB::transaction(function () use ($mailDomain, $actor, $method): void {
            $mailDomain->forceFill(['verified_at' => now(), 'verification_token' => null])->save();
            $mailDomain->bumpDesiredStateVersion();

            $correlationId = (string) Str::uuid();

            AuditEvent::record($mailDomain, 'mail_domain.verified', $actor, $correlationId, ['method' => $method]);

            app(RecordsProvisioningOperation::class)->record(
                $mailDomain,
                app(ResolvesMailCapableNode::class)->resolveFor($mailDomain->node),
                ProvisioningVerb::Update,
                $mailDomain->toProvisioningPayload(),
                $correlationId,
                $mailDomain->desired_state_version,
            );
        });
    }
}
