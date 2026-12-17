<?php

use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Jobs\IssueAcmeCertificate;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;
use App\Services\Provisioning\DaemonProvisioner;

/**
 * Starts one of IssueAcmeCertificate's steps with the production (daemon) provisioner, which never
 * answers at once, and returns a reader for its result as a later run of the job sees it.
 *
 * @return Closure(int): mixed the result, read with the given number of seconds left to wait
 */
function stepWithDaemon(WebDomain $webDomain): Closure
{
    $job = new IssueAcmeCertificate($webDomain);
    $start = function (WebDomain $webDomain): int {
        $this->provisioner = new DaemonProvisioner;

        return $this->startOperation($webDomain, 'tls.acme.v1', ProvisioningVerb::Create, ['kind' => 'http01_challenge', 'token' => 't', 'key_authorization' => 'k'], 1);
    };
    $operationId = Closure::bind($start, $job, IssueAcmeCertificate::class)($webDomain);

    return Closure::bind(
        fn (int $secondsLeft): mixed => $this->operationResult(['phase' => 'staging', 'operation_id' => $operationId, 'wait_until' => now()->addSeconds($secondsLeft)->getTimestamp()]),
        $job,
        IssueAcmeCertificate::class,
    );
}

test('with the daemon driver a step is dispatched to the domain\'s node and read once the node reports it', function () {
    $webDomain = WebDomain::factory()->create();

    $result = stepWithDaemon($webDomain);

    $operation = ProvisioningOperation::query()->where('provisionable_id', $webDomain->id)->sole();
    expect($result(60))->toBeNull()
        ->and($operation->status)->toBe(ProvisioningStatus::Dispatched)
        ->and($operation->node_id)->toBe($webDomain->node_id)
        ->and($operation->capability)->toBe('tls.acme.v1');

    $operation->update(['status' => ProvisioningStatus::Applied, 'completed_at' => now()]);

    expect($result(60)->status)->toBe(ProvisioningStatus::Applied);
});

test('a step the node never reports fails with a clear message after the timeout', function () {
    $webDomain = WebDomain::factory()->create();
    config(['acme.operation_timeout' => 3]);

    $result = stepWithDaemon($webDomain);

    expect(fn () => $result(-1))
        ->toThrow(RuntimeException::class, 'The node did not apply the tls.acme.v1 create within 3 seconds.');
});
