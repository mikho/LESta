<?php

use App\Actions\Accounts\DeleteAccount;
use App\Models\Account;
use App\Models\AccountBackup;
use App\Models\AccountNodeIdentity;
use App\Models\AuditEvent;
use App\Models\CronJob;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\ProvisioningOperation;
use App\Models\TenantDatabase;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\DB;

test('deleting a suspended account force-unsuspends then deletes as one action', function () {
    $account = Account::factory()->suspended()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $id = $account->id;

    app(DeleteAccount::class)->handle($owner, $account);

    expect(Account::find($id))->toBeNull()
        ->and(AuditEvent::where('action', 'account.deleted')->where('auditable_id', $id)->exists())->toBeTrue();
});

test('a provider admin with accounts.delete can delete an account directly, cascading into its own web domains', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    $account = Account::factory()->create();
    AccountNodeIdentity::factory()->for($account)->for($node)->create(['system_username' => 'lesta-t'.$account->id]);
    $webDomain = WebDomain::factory()->for($account)->for($node)->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $accountId = $account->id;
    $webDomainId = $webDomain->id;

    app(DeleteAccount::class)->handle($admin, $account);

    expect(Account::find($accountId))->toBeNull()
        // The cascade into WebDomainPolicy::delete must not throw for this same admin: it
        // recognizes the identical accounts.delete permission that already authorized the
        // top-level action, not a second, independent grant.
        ->and(WebDomain::find($webDomainId))->toBeNull()
        ->and(AuditEvent::where('action', 'account.deleted')->where('auditable_id', $accountId)->exists())->toBeTrue();
});

test('deleting an account with a real tenant database or cron job no longer throws a raw foreign-key exception', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'database.tenant.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'scheduler.account-cron.v1']);
    $account = Account::factory()->create();
    $tenantDatabase = TenantDatabase::factory()->for($account)->for($node)->create();
    $cronJob = CronJob::factory()->for($account)->for($node)->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $accountId = $account->id;

    // Confirmed as a real, reproducible bug before this fix: tenant_databases.account_id and
    // cron_jobs.account_id are both restrictOnDelete, not cascadeOnDelete, so the final
    // $account->delete() call threw a raw, uncaught Illuminate\Database\QueryException without
    // this fix -- never a graceful error, and never actually deleting anything.
    app(DeleteAccount::class)->handle($owner, $account);

    expect(Account::find($accountId))->toBeNull()
        ->and(TenantDatabase::find($tenantDatabase->id))->toBeNull()
        ->and(CronJob::find($cronJob->id))->toBeNull();
});

test('deleting an account records the removal of its sealed backups and tells the node to purge its files', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'backup.encrypted-artifacts.v1']);
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $identity = AccountNodeIdentity::factory()->for($account)->for($node)->create(['system_username' => 'lesta-t'.$account->id]);
    $backup = AccountBackup::factory()->completed()->for($account)->for($node)->create();

    app(DeleteAccount::class)->handle($owner, $account);

    $backupDelete = ProvisioningOperation::where('provisionable_type', $backup->getMorphClass())->where('provisionable_id', $backup->id)->where('operation', 'delete')->first();
    $identityDelete = ProvisioningOperation::where('provisionable_type', $identity->getMorphClass())->where('provisionable_id', $identity->id)->where('operation', 'delete')->first();

    expect(AccountBackup::find($backup->id))->toBeNull()
        ->and($backupDelete?->capability)->toBe('backup.encrypted-artifacts.v1')
        ->and($backupDelete?->payload)->toBe(['artifact_path' => $backup->artifact_path])
        ->and($identityDelete?->payload)->toMatchArray(['username' => 'lesta-t'.$account->id, 'purge_data' => true]);
});

test('deleting an account deletes the logins that had no other account, and only those', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $account = Account::factory()->create();
    $onlyHere = Membership::factory()->for($account)->create()->user;
    $elsewhereToo = Membership::factory()->for($account)->create()->user;
    Membership::factory()->for(Account::factory())->for($elsewhereToo)->create();
    DB::table('sessions')->insert(['id' => 'gone', 'user_id' => $onlyHere->id, 'payload' => '', 'last_activity' => now()->timestamp]);

    app(DeleteAccount::class)->handle($admin, $account);

    expect(User::find($onlyHere->id))->toBeNull()
        ->and(User::find($elsewhereToo->id))->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $onlyHere->id)->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'user.deleted')->sole()->metadata)->toBe(['reason' => 'account_deleted']);
});

test('an owner who deletes their own account keeps their login', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;

    app(DeleteAccount::class)->handle($owner, $account);

    expect(User::find($owner->id))->not->toBeNull();
});
