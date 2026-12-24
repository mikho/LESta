<?php

use App\Actions\Provisioning\CompletesProvisioningOperation;
use App\Console\Commands\ReencryptSecrets;
use App\Enums\ProvisioningStatus;
use App\Enums\ProvisioningVerb;
use App\Models\AccountInvitation;
use App\Models\AdminerAccessToken;
use App\Models\ApiToken;
use App\Models\CronJob;
use App\Models\CronJobExecution;
use App\Models\MetricsCollection;
use App\Models\Node;
use App\Models\OperationHandout;
use App\Models\ProvisioningOperation;
use App\Models\TenantDatabase;
use App\Models\WebDomain;
use App\Services\Provisioning\ProvisioningResult;
use Illuminate\Support\Facades\DB;

/**
 * An operation for $webDomain with the given age in days.
 *
 * @param  array<string, mixed>  $attributes
 */
function agedOperation(WebDomain $webDomain, int $days, array $attributes = []): ProvisioningOperation
{
    $operation = ProvisioningOperation::factory()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'resource_id' => $webDomain->uuid,
        'status' => ProvisioningStatus::Applied,
        ...$attributes,
    ]);

    DB::table('provisioning_operations')->where('id', $operation->id)->update(['created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)]);

    return $operation;
}

test('what a node read back is stored encrypted', function () {
    $operation = ProvisioningOperation::factory()->create();
    $operation->forceFill(['data' => ['content_base64' => 'c2VjcmV0']])->save();

    $stored = DB::table('provisioning_operations')->where('id', $operation->id)->value('data');

    expect($stored)->not->toContain('c2VjcmV0')
        ->and($operation->refresh()->data)->toBe(['content_base64' => 'c2VjcmV0']);
});

test('a confirmed signature is stored encrypted and covered by key rotation', function () {
    $operation = ProvisioningOperation::factory()->create();
    $handout = OperationHandout::create([
        'operation_id' => 'op-1',
        'provisioning_operation_id' => $operation->id,
        'node_id' => Node::factory()->create()->id,
        'expires_at' => now()->addHour(),
        'signed' => ['signed' => 'restore-key-material', 'key_id' => 1, 'signature' => 'sig'],
    ]);

    expect(DB::table('operation_handouts')->where('id', $handout->id)->value('signed'))->not->toContain('restore-key-material')
        ->and($handout->refresh()->signed['signed'])->toBe('restore-key-material')
        ->and(ReencryptSecrets::MODELS)->toContain(OperationHandout::class);
});

test('read-back data is cleared after a day, not before, and never while the operation runs', function () {
    $webDomain = WebDomain::factory()->create();
    $old = agedOperation($webDomain, 2);
    $fresh = agedOperation($webDomain, 0);
    $running = agedOperation($webDomain, 2, ['status' => ProvisioningStatus::Dispatched]);

    foreach ([$old, $fresh, $running] as $operation) {
        ProvisioningOperation::withoutTimestamps(fn () => $operation->forceFill(['data' => ['lines' => ['203.0.113.9 GET /']]])->save());
    }

    $this->artisan('provisioning:prune')->assertSuccessful();

    expect($old->refresh()->data)->toBeNull()
        ->and($fresh->refresh()->data)->not->toBeNull()
        ->and($running->refresh()->data)->not->toBeNull();
});

test('old operations go, except the newest one of a resource and anything unfinished', function () {
    $webDomain = WebDomain::factory()->create();
    $superseded = agedOperation($webDomain, 120);
    $newest = agedOperation($webDomain, 100);

    $other = WebDomain::factory()->create();
    $unfinished = agedOperation($other, 120, ['status' => ProvisioningStatus::Pending]);
    $recent = agedOperation($other, 10);

    $gone = WebDomain::factory()->create();
    $lastOfDeleted = agedOperation($gone, 120, ['operation' => ProvisioningVerb::Delete]);

    $this->artisan('provisioning:prune')->assertSuccessful();

    expect(ProvisioningOperation::query()->whereKey([$superseded->id, $lastOfDeleted->id])->count())->toBe(0)
        ->and(ProvisioningOperation::query()->whereKey([$newest->id, $unfinished->id, $recent->id])->count())->toBe(3);
});

test('model:prune removes old cron runs and expired hand-off tokens', function () {
    $job = CronJob::factory()->create();
    $oldRun = CronJobExecution::create(['cron_job_id' => $job->id, 'started_at' => now()->subDays(31), 'finished_at' => now(), 'exit_code' => 0, 'output' => '']);
    DB::table('cron_job_executions')->where('id', $oldRun->id)->update(['created_at' => now()->subDays(31)]);
    $newRun = CronJobExecution::create(['cron_job_id' => $job->id, 'started_at' => now(), 'finished_at' => now(), 'exit_code' => 0, 'output' => '']);

    $database = TenantDatabase::factory()->create();
    $oldToken = AdminerAccessToken::create(['token_hash' => 'a', 'tenant_database_id' => $database->id, 'expires_at' => now()->subDays(2)]);
    $newToken = AdminerAccessToken::create(['token_hash' => 'b', 'tenant_database_id' => $database->id, 'expires_at' => now()->addMinute()]);

    $this->artisan('model:prune', ['--model' => [CronJobExecution::class, AdminerAccessToken::class]])->assertSuccessful();

    expect(CronJobExecution::query()->pluck('id')->all())->toBe([$newRun->id])
        ->and(AdminerAccessToken::query()->pluck('id')->all())->toBe([$newToken->id]);
});

test('model:prune removes invitations and API tokens a while after they expired', function () {
    $oldInvitation = AccountInvitation::factory()->create(['expires_at' => now()->subDays(31)]);
    $recentInvitation = AccountInvitation::factory()->create(['expires_at' => now()->subDays(29)]);
    $oldToken = ApiToken::factory()->create(['expires_at' => now()->subDays(31)]);
    $recentToken = ApiToken::factory()->create(['expires_at' => now()->subDays(29)]);

    $this->artisan('model:prune', ['--model' => [AccountInvitation::class, ApiToken::class]])->assertSuccessful();

    expect(AccountInvitation::query()->pluck('id')->all())->toBe([$recentInvitation->id])
        ->and(ApiToken::query()->pluck('id')->all())->toBe([$recentToken->id]);
});

test('model:prune removes old finished usage collections with their operations, never one still running', function () {
    $node = Node::factory()->create();
    $collection = fn (int $days, ProvisioningStatus $status): MetricsCollection => tap(MetricsCollection::factory()->for($node)->create(), function (MetricsCollection $collection) use ($days, $status, $node): void {
        ProvisioningOperation::factory()->create(['provisionable_type' => $collection->getMorphClass(), 'provisionable_id' => $collection->id, 'resource_id' => $collection->uuid, 'node_id' => $node->id, 'status' => $status]);
        DB::table('metrics_collections')->where('id', $collection->id)->update(['created_at' => now()->subDays($days)]);
    });

    $old = $collection(91, ProvisioningStatus::Applied);
    $running = $collection(91, ProvisioningStatus::Dispatched);
    $recent = $collection(5, ProvisioningStatus::Applied);

    $this->artisan('model:prune', ['--model' => [MetricsCollection::class]])->assertSuccessful();

    expect(MetricsCollection::query()->pluck('id')->sort()->values()->all())->toBe([$running->id, $recent->id])
        ->and(ProvisioningOperation::query()->where('provisionable_type', $old->getMorphClass())->where('provisionable_id', $old->id)->exists())->toBeFalse()
        ->and(ProvisioningOperation::query()->where('provisionable_type', $old->getMorphClass())->count())->toBe(2);
});

test('cache:prune-expired deletes expired rows of the database cache store and keeps live ones', function () {
    DB::table('cache')->insert([
        ['key' => 'expired-limiter', 'value' => 'i:1;', 'expiration' => now()->subMinute()->getTimestamp()],
        ['key' => 'live-limiter', 'value' => 'i:1;', 'expiration' => now()->addMinute()->getTimestamp()],
    ]);
    DB::table('cache_locks')->insert(['key' => 'expired-lock', 'owner' => 'x', 'expiration' => now()->subMinute()->getTimestamp()]);

    $this->artisan('cache:prune-expired')->assertSuccessful();

    expect(DB::table('cache')->pluck('key')->all())->toBe(['live-limiter'])
        ->and(DB::table('cache_locks')->count())->toBe(0);
});

test('a finished file manager upload no longer holds the file in its payload', function () {
    $webDomain = WebDomain::factory()->create();
    $upload = agedOperation($webDomain, 0, ['capability' => 'files.manager.v1', 'operation' => ProvisioningVerb::Create, 'status' => ProvisioningStatus::Dispatched, 'payload' => ['path' => 'a.bin', 'content_base64' => base64_encode(random_bytes(3000))]]);

    app(CompletesProvisioningOperation::class)->handle($upload, new ProvisioningResult(status: ProvisioningStatus::Applied, observedStateVersion: null, observedStateDigest: null, generationId: null, errors: [], completedAt: now()));

    expect($upload->refresh()->payload)->toMatchArray(['path' => 'a.bin', 'content_base64' => '']);
});

test('what the file manager read is cleared after minutes, other read-back data and running operations are not', function () {
    $webDomain = WebDomain::factory()->create();
    $read = agedOperation($webDomain, 0, ['capability' => 'files.manager.v1']);
    $freshRead = agedOperation($webDomain, 0, ['capability' => 'files.manager.v1']);
    $runningRead = agedOperation($webDomain, 0, ['capability' => 'files.manager.v1', 'status' => ProvisioningStatus::Dispatched]);
    $other = agedOperation($webDomain, 0, ['capability' => 'web.nginx.v1']);
    $oldUpload = agedOperation($webDomain, 0, ['capability' => 'files.manager.v1', 'operation' => ProvisioningVerb::Update, 'payload' => ['path' => 'a.bin', 'content_base64' => base64_encode(random_bytes(3000))]]);

    foreach ([$read, $freshRead, $runningRead, $other] as $operation) {
        ProvisioningOperation::withoutTimestamps(fn () => $operation->forceFill(['data' => ['content_base64' => 'c2VjcmV0']])->save());
    }

    DB::table('provisioning_operations')->whereIn('id', [$read->id, $runningRead->id, $other->id])->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('provisioning:prune-file-data')->assertSuccessful();

    expect($read->refresh()->data)->toBeNull()
        ->and($freshRead->refresh()->data)->not->toBeNull()
        ->and($runningRead->refresh()->data)->not->toBeNull()
        ->and($other->refresh()->data)->not->toBeNull()
        ->and($oldUpload->refresh()->payload['content_base64'])->toBe('');
});
