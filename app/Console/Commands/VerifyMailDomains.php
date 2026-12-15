<?php

namespace App\Console\Commands;

use App\Actions\Mail\VerifyMailDomain;
use App\Models\MailDomain;
use Illuminate\Console\Command;

/**
 * Checks the TXT record of every mail domain that still waits for proof of control. A domain that
 * has waited longer than the configured days is left to its owner's "Check now" button.
 */
class VerifyMailDomains extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'mail:verify-domains {--approve= : Approve this domain by hand, without its TXT record}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify pending mail domains from their DNS TXT record, or approve one by hand.';

    public function handle(VerifyMailDomain $verifyMailDomain): int
    {
        $approve = $this->option('approve');

        if (is_string($approve) && $approve !== '') {
            $mailDomain = MailDomain::query()->where('domain', MailDomain::normalizeDomain($approve))->first();

            if ($mailDomain === null) {
                $this->error("No mail domain [{$approve}].");

                return self::FAILURE;
            }

            $verifyMailDomain->markVerified($mailDomain, null, 'manual');
            $this->info("{$mailDomain->domain} is verified.");

            return self::SUCCESS;
        }

        $verified = 0;

        MailDomain::query()
            ->whereNull('verified_at')
            ->where('created_at', '>=', now()->subDays((int) config('provisioning.domain_verification.check_days')))
            ->chunkById(100, function ($mailDomains) use ($verifyMailDomain, &$verified): void {
                foreach ($mailDomains as $mailDomain) {
                    if ($verifyMailDomain->check($mailDomain)) {
                        $verified++;
                    }
                }
            });

        $this->info("Verified {$verified} mail domain(s).");

        return self::SUCCESS;
    }
}
