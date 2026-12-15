<?php

namespace App\Jobs;

use AcmePhp\Core\Challenge\Dns\DnsDataExtractor;
use AcmePhp\Core\Challenge\Http\HttpDataExtractor;
use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Ssl\Certificate;
use AcmePhp\Ssl\CertificateRequest;
use AcmePhp\Ssl\CertificateResponse;
use AcmePhp\Ssl\DistinguishedName;
use AcmePhp\Ssl\Generator\KeyPairGenerator;
use App\Actions\Acme\EnsuresAcmeAccountExists;
use App\Actions\Provisioning\ResolvesDnsCapableNode;
use App\Contracts\Provisioner;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Enums\SslMode;
use App\Models\DnsZone;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Acme\AcmeClientFactory;
use App\Services\Provisioning\ProvisioningResult;
use App\Services\Provisioning\RequestDigest;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * The real ACME v2 protocol client (via acmephp/core), run as a queued job
 * because a real challenge/validation round trip is a multi-step,
 * multi-minute process the strictly one-shot node protocol cannot itself
 * wait on (see internal/capability/acme's own package doc comment on the Go
 * side). This job has normal DB access and unbounded wall-clock time; the Go
 * tls.acme.v1 capability it drives never renders a template, never invokes
 * an external binary, and never health-checks anything -- it only ever
 * writes (or, for a challenge, removes) plain files under its own owned
 * root.
 *
 * The ACME *account* key that signs every request this job makes to the CA
 * never appears anywhere this job touches a queue: it lives only in
 * AcmeAccount::$account_key, encrypted at rest, reconstructed fresh by
 * AcmeClientFactory each time this job runs. A domain's own issued
 * certificate/private key is a different thing entirely -- it must reach the
 * node's disk in cleartext for nginx to terminate TLS, so it travels through
 * a normal ProvisioningOperation payload like any other desired-state field.
 */
class IssueAcmeCertificate implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * One run waits on the certificate authority (acme.challenge_timeout and acme.order_timeout)
     * and on the node for each of its steps (acme.operation_timeout): 420 seconds at the defaults.
     * The timeout leaves room beyond that, so the job ends by itself and removes its challenge;
     * a job the worker has to kill leaves the challenge behind.
     */
    public int $timeout = 540;

    /**
     * Attempts are spent only by a release() when a rate limit is reached. A failed order is
     * retried by the renewal schedule's own backoff (isInBackoffWindow), never by the queue, so one
     * exception or one timeout ends the job.
     */
    public int $tries = 30;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * One job a domain at a time: a domain saved twenty times is still one order. The lock is
     * freed when the job ends, and by itself after this many seconds if the job was lost.
     */
    public int $uniqueFor = 3600;

    private Provisioner $provisioner;

    /**
     * @param  bool  $preferDns01  Explicit opt-in only: DNS-01 is never selected just because a
     *                             matching DnsZone happens to exist. There is deliberately no
     *                             auto-detection heuristic (see WebDomain::resolveDnsZone()'s own
     *                             doc comment for the same "no evidence yet" reasoning).
     */
    public function __construct(
        public WebDomain $webDomain,
        public bool $preferDns01 = false,
    ) {
        // Its own queue when one is configured (acme.queue), so an order that waits on the
        // certificate authority holds no worker that operations, webhooks and mail need.
        $this->onQueue(config('acme.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->webDomain->getKey();
    }

    public function handle(EnsuresAcmeAccountExists $ensuresAcmeAccountExists, AcmeClientFactory $clientFactory, Provisioner $provisioner): void
    {
        $this->provisioner = $provisioner;

        // Everything that costs nothing first, so a job that has no order to place never uses up
        // the hourly budget every other domain shares.
        $webDomain = $this->webDomain->fresh();
        if ($webDomain === null || $webDomain->ssl_mode !== SslMode::LetsEncrypt) {
            return;
        }

        if ($this->isInBackoffWindow($webDomain) || $this->hasFreshCertificate($webDomain)) {
            return;
        }

        // Out of budget: wait for it, in the queue, and try again. Nothing is recorded on the
        // domain, the order is only late.
        $wait = $this->secondsUntilWithinRateLimits($webDomain);

        if ($wait > 0) {
            $this->release($wait);

            return;
        }

        $dnsZone = $this->preferDns01 ? $webDomain->resolveDnsZone() : null;
        $useDns01 = $dnsZone !== null;

        $cleanup = null;
        $account = null;

        try {
            // Account setup lives inside this same try block: a
            // registration failure (network error, CA rejection) must be
            // recorded as last_certificate_error and left for the next
            // scheduled attempt like any other failure, never left to
            // propagate uncaught and fail the job outright (which would
            // defeat this job's own bounded-retry design -- see
            // secondsUntilWithinRateLimits/isInBackoffWindow).
            $account = $ensuresAcmeAccountExists->handle();
            $client = $clientFactory->forAccount($account);

            // Deliberately requestOrder()+finalizeOrder() on the SAME
            // CertificateOrder object throughout, never the
            // requestAuthorization()/requestCertificate() convenience pair:
            // requestCertificate() creates a *second*, brand-new order
            // internally, which is not guaranteed to inherit this order's
            // own just-validated authorization (confirmed against a real
            // Pebble instance: the second order's own authorization comes
            // back "pending" again, and finalizing it fails with
            // "Order's status ... was not ready"). Keeping and finalizing
            // the exact order whose authorization was actually validated is
            // the correct ACME v2 flow.
            $order = $client->requestOrder([$webDomain->domain]);
            $challenges = $order->getAuthorizationChallenges($webDomain->domain);
            $challenge = $this->selectChallenge($challenges, $useDns01);

            $cleanup = $useDns01
                ? $this->stageDns01($dnsZone, $challenge)
                : $this->stageHttp01($webDomain, $challenge);

            $client->challengeAuthorization($challenge, (int) config('acme.challenge_timeout', 90));

            $domainKeyPair = (new KeyPairGenerator)->generateKeyPair();
            $csr = new CertificateRequest(new DistinguishedName($webDomain->domain), $domainKeyPair);
            $response = $client->finalizeOrder($order, $csr, (int) config('acme.order_timeout', 90));

            $this->installCertificate($webDomain, $response);

            $webDomain->forceFill([
                'certificate_authority' => (string) parse_url($account->directory_url, PHP_URL_HOST),
                'certificate_issued_at' => now(),
                'certificate_expires_at' => $this->certificateExpiry($response->getCertificate()),
                'last_certificate_error' => null,
            ])->save();

            // Deliberately its own try/catch, never allowed to fall through
            // to the outer catch's plain error: the certificate is already
            // issued and installed by this point. Telling the web server is
            // its own retried job (see UpdateWebCapabilityCertificate), which
            // records an "issued, but not served" error if it never succeeds;
            // the same error is recorded here if it can't even be dispatched.
            try {
                UpdateWebCapabilityCertificate::dispatch($webDomain);
            } catch (Throwable $webCapabilityDispatchError) {
                $webDomain->forceFill([
                    'last_certificate_error' => Str::limit(UpdateWebCapabilityCertificate::ERROR_PREFIX.$webCapabilityDispatchError->getMessage(), 500, ''),
                ])->save();

                report($webCapabilityDispatchError);
            }
        } catch (Throwable $e) {
            $webDomain->forceFill([
                'last_certificate_error' => Str::limit($e->getMessage(), 500, ''),
            ])->save();

            report($e);
        } finally {
            // Deliberately its own try/catch too: a cleanup failure (e.g. a
            // network error removing the challenge file) must never escape
            // handle() uncaught -- that would let the queue worker mark this
            // job "failed" and retry it per Laravel's own queue semantics,
            // defeating this job's own bounded-retry design (see
            // secondsUntilWithinRateLimits/isInBackoffWindow) entirely.
            try {
                if ($cleanup !== null) {
                    $cleanup();
                }
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }
        }
    }

    /**
     * The ADR's "per-account and per-node rate limits": issuance attempts an hour for one account
     * (so one customer cannot use up everyone's) and across every domain. Counts this attempt
     * against both and returns 0, or returns the seconds until the fuller of the two has room.
     */
    private function secondsUntilWithinRateLimits(WebDomain $webDomain): int
    {
        $limits = [
            'acme-issuance:account:'.$webDomain->account_id => (int) config('acme.rate_limit_per_account_per_hour', 5),
            'acme-issuance' => (int) config('acme.rate_limit_per_hour', 20),
        ];

        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(60, RateLimiter::availableIn($key));
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 3600);
        }

        return 0;
    }

    /**
     * A certificate that is not yet inside the renewal window. A second job for a domain that
     * just got its certificate (a save while the first was running) has nothing to do.
     */
    private function hasFreshCertificate(WebDomain $webDomain): bool
    {
        return $webDomain->certificate_issued_at !== null
            && $webDomain->last_certificate_error === null
            && $webDomain->certificate_expires_at !== null
            && $webDomain->certificate_expires_at->gt(now()->addDays((int) config('acme.renew_within_days', 30)));
    }

    /**
     * Bounds retries for a single domain: a domain whose most recent
     * issuance attempt failed is left alone for retry_after_hours, measured
     * from WebDomain's own updated_at (bumped every time
     * last_certificate_error is written), needing no dedicated
     * next-attempt-at column.
     */
    private function isInBackoffWindow(WebDomain $webDomain): bool
    {
        if ($webDomain->last_certificate_error === null) {
            return false;
        }

        $retryAfterHours = (int) config('acme.retry_after_hours', 6);

        return $webDomain->updated_at !== null && $webDomain->updated_at->gt(now()->subHours($retryAfterHours));
    }

    /**
     * @param  AuthorizationChallenge[]  $challenges
     */
    private function selectChallenge(array $challenges, bool $useDns01): AuthorizationChallenge
    {
        $wanted = $useDns01 ? 'dns-01' : 'http-01';

        foreach ($challenges as $challenge) {
            if ($challenge->getType() === $wanted) {
                return $challenge;
            }
        }

        throw new \RuntimeException("The Certificate Authority did not offer a {$wanted} challenge for this authorization.");
    }

    /**
     * Stages an HTTP-01 challenge by dispatching a real tls.acme.v1 `create`
     * operation directly (bypassing the queue -- this job already *is* the
     * queued context). Returns the cleanup closure that removes the
     * challenge file again, always run in handle()'s own finally block.
     */
    private function stageHttp01(WebDomain $webDomain, AuthorizationChallenge $challenge): \Closure
    {
        $extractor = new HttpDataExtractor;
        $token = $challenge->getToken();
        $keyAuthorization = $extractor->getCheckContent($challenge);

        $payload = [
            'kind' => 'http01_challenge',
            'token' => $token,
            'key_authorization' => $keyAuthorization,
        ];

        $result = $this->applyDirect($webDomain, 'tls.acme.v1', ProvisioningVerb::Create, $payload, $webDomain->desired_state_version);

        if (! $this->isSuccessResult($result)) {
            throw new \RuntimeException('Failed to stage the HTTP-01 challenge via tls.acme.v1: '.$this->describeErrors($result));
        }

        return function () use ($webDomain, $token, $keyAuthorization): void {
            $this->applyDirect($webDomain, 'tls.acme.v1', ProvisioningVerb::Delete, [
                'kind' => 'http01_challenge',
                'token' => $token,
                'key_authorization' => $keyAuthorization,
            ], $webDomain->desired_state_version);
        };
    }

    /**
     * Stages a DNS-01 challenge. The `_acme-challenge` TXT value is
     * ephemeral, system-owned metadata -- it never becomes a real, persisted
     * DnsRecord row a tenant could see or edit. Instead, the zone's own
     * current toProvisioningPayload() is submitted directly with the
     * challenge record injected, applied, then re-submitted without it,
     * restoring the zone to exactly what dns_records itself still holds.
     */
    private function stageDns01(DnsZone $dnsZone, AuthorizationChallenge $challenge): \Closure
    {
        $extractor = new DnsDataExtractor;
        $recordValue = $extractor->getRecordValue($challenge);

        $capability = app(ResolvesDnsCapableNode::class)->resolveFor($dnsZone->node);
        $restorePayload = $dnsZone->toProvisioningPayload();

        $ephemeralPayload = $restorePayload;
        $ephemeralPayload['records'][] = [
            'name' => '_acme-challenge',
            'type' => 'TXT',
            'priority' => null,
            'value' => $recordValue,
            'suspended' => false,
        ];

        $result = $this->applyDirect($dnsZone, $capability, ProvisioningVerb::Update, $ephemeralPayload, $dnsZone->desired_state_version);

        if (! $this->isSuccessResult($result)) {
            throw new \RuntimeException('Failed to stage the DNS-01 ephemeral TXT record: '.$this->describeErrors($result));
        }

        return function () use ($dnsZone, $capability, $restorePayload): void {
            $this->applyDirect($dnsZone, $capability, ProvisioningVerb::Update, $restorePayload, $dnsZone->desired_state_version);
        };
    }

    private function installCertificate(WebDomain $webDomain, CertificateResponse $response): void
    {
        $certificate = $response->getCertificate();

        $fullChainPem = $certificate->getPEM();
        foreach ($certificate->getIssuerChain() as $issuer) {
            $fullChainPem .= $issuer->getPEM();
        }

        $privateKeyPem = $response->getCertificateRequest()->getKeyPair()->getPrivateKey()->getPEM();

        $payload = [
            'kind' => 'certificate',
            'domain' => $webDomain->domain,
            'full_chain_pem' => $fullChainPem,
            'private_key_pem' => $privateKeyPem,
        ];

        $result = $this->applyDirect($webDomain, 'tls.acme.v1', ProvisioningVerb::Update, $payload, $webDomain->desired_state_version);

        if (! $this->isSuccessResult($result)) {
            throw new \RuntimeException('Failed to install the issued certificate via tls.acme.v1: '.$this->describeErrors($result));
        }
    }

    private function certificateExpiry(Certificate $certificate): Carbon
    {
        $parsed = openssl_x509_parse($certificate->getPEM());

        if ($parsed === false || ! isset($parsed['validTo_time_t'])) {
            throw new \RuntimeException('Failed to parse the issued certificate to determine its expiry.');
        }

        return Carbon::createFromTimestamp($parsed['validTo_time_t']);
    }

    /**
     * Applies one operation this job needs on the domain's own node and returns its result: the
     * challenge, the certificate, or the cleanup, each a step the next one depends on. The row is
     * recorded and committed with its node and Dispatched first. A provisioner that answers at
     * once (the fake one) gives the result directly; the real one never does: the node takes the
     * operation through its fast lane (ProvisioningOperation::FAST_LANE, every two seconds) and
     * reports back over agent/v1/operation-results, so this waits for that report, at most
     * acme.operation_timeout seconds.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyDirect(Model $provisionable, string $capability, ProvisioningVerb $operation, array $payload, int $desiredStateVersion): ProvisioningResult
    {
        $row = DB::transaction(function () use ($provisionable, $capability, $operation, $payload, $desiredStateVersion): ProvisioningOperation {
            $resourceId = $provisionable->uuid; // @phpstan-ignore property.notFound

            $row = ProvisioningOperation::create([
                'provisionable_type' => $provisionable->getMorphClass(),
                'provisionable_id' => $provisionable->getKey(),
                'node_id' => $provisionable->getAttribute('node_id'),
                'resource_id' => $resourceId,
                'capability' => $capability,
                'operation' => $operation,
                'status' => ProvisioningStatus::Pending,
                'desired_state_version' => $desiredStateVersion,
                'payload' => $payload,
                'correlation_id' => (string) Str::uuid(),
                'idempotency_key' => (string) Str::uuid(),
                'issued_at' => now(),
                'request_digest' => RequestDigest::for($capability, $operation->value, $resourceId, $desiredStateVersion, $payload),
            ]);

            $row->forceFill([
                'status' => ProvisioningStatus::Dispatched,
                'dispatched_at' => now(),
                'attempts' => 1,
                'deadline' => now()->addMinutes((int) config('provisioning.dispatch_deadline_minutes', 5)),
            ])->save();

            return $row;
        });

        $result = $this->provisioner->apply($row);

        if ($result !== null) {
            $row->forceFill([
                'status' => $result->status,
                'observed_state_version' => $result->observedStateVersion,
                'observed_state_digest' => $result->observedStateDigest,
                'generation_id' => $result->generationId,
                'errors' => $result->errors,
                'completed_at' => $result->completedAt,
            ])->save();

            return $result;
        }

        $waitUntil = now()->addSeconds((int) config('acme.operation_timeout', 60));

        while (now()->lt($waitUntil)) {
            $row->refresh();

            if (! in_array($row->status, [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched], true)) {
                return new ProvisioningResult(
                    $row->status,
                    $row->observed_state_version,
                    $row->observed_state_digest,
                    $row->generation_id,
                    $row->errors ?? [],
                    $row->completed_at ?? now(),
                );
            }

            Sleep::for(1)->second();
        }

        throw new \RuntimeException("The node did not apply the {$capability} {$operation->value} within ".config('acme.operation_timeout', 60).' seconds.');
    }

    private function isSuccessResult(ProvisioningResult $result): bool
    {
        return in_array($result->status, [ProvisioningStatus::Applied, ProvisioningStatus::AlreadyApplied], true);
    }

    private function describeErrors(ProvisioningResult $result): string
    {
        if ($result->errors === []) {
            return "status={$result->status->value}";
        }

        return implode('; ', array_map(fn (array $e): string => $e['code'].': '.$e['message'], $result->errors));
    }
}
