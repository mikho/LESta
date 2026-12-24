<?php

use App\Actions\Accounts\SuspendAccount;
use App\Actions\CronJobs\SuspendCronJob;
use App\Actions\CronJobs\UpdateCronJob;
use App\Actions\Dns\SuspendDnsRecord;
use App\Actions\Dns\SuspendDnsZone;
use App\Actions\Dns\UpdateDnsZone;
use App\Actions\Domains\SuspendWebDomain;
use App\Actions\Domains\UpdateWebDomain;
use App\Actions\Mail\SuspendMailAccount;
use App\Enums\SuspensionSource;
use App\Models\Account;
use App\Models\AccountNodeIdentity;
use App\Models\AuditEvent;
use App\Models\CronJob;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\MailAccount;
use App\Models\MailDomain;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Validation\ValidationException;

/**
 * Puts $account under a new reseller account and returns that reseller account's owner.
 */
function resellerOwnerOf(Account $account): User
{
    $resellerAccount = Account::factory()->create();
    $account->forceFill(['reseller_account_id' => $resellerAccount->id])->save();

    return Membership::factory()->for($resellerAccount)->owner()->create()->user;
}

test('a provider suspension of an account its owner already suspended is not dropped (scan F19)', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendAccount::class)->handle($owner, $account);
    app(SuspendAccount::class)->handle($admin, $account);

    expect($account->refresh()->suspension_source)->toBe(SuspensionSource::Provider)
        ->and(AuditEvent::where('action', 'account.suspension_raised')->where('auditable_id', $account->id)->exists())->toBeTrue();

    $this->actingAs($owner)->post(route('accounts.unsuspend', $account))->assertForbidden();
    expect($account->refresh()->isSuspended())->toBeTrue();
});

test('suspending again at the same or a lower level changes nothing', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendAccount::class)->handle($admin, $account);
    app(SuspendAccount::class)->handle($admin, $account);

    expect($account->refresh()->suspension_source)->toBe(SuspensionSource::Provider)
        ->and(AuditEvent::where('action', 'account.suspension_raised')->exists())->toBeFalse();
});

test('a provider suspension of a DNS zone its owner already suspended is not dropped (scan F57)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $dnsZone = DnsZone::factory()->for($node)->create();
    $owner = Membership::factory()->for($dnsZone->account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendDnsZone::class)->handle($owner, $dnsZone);
    app(SuspendDnsZone::class)->handle($admin, $dnsZone);

    expect($dnsZone->refresh()->suspension_source)->toBe(SuspensionSource::Provider);
    $this->actingAs($owner)->post(route('dns.unsuspend', $dnsZone))->assertForbidden();
});

test('a reseller suspension of a mailbox is the reseller\'s, so the owner can neither lift nor delete it (scan F18)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'mail.smtp-imap.v1']);
    $mailDomain = MailDomain::factory()->for($node)->create();
    $mailAccount = MailAccount::factory()->for($mailDomain)->create();
    $owner = Membership::factory()->for($mailDomain->account)->owner()->create()->user;
    $reseller = resellerOwnerOf($mailDomain->account);

    app(SuspendMailAccount::class)->handle($reseller, $mailAccount);

    expect($mailAccount->refresh()->suspension_source)->toBe(SuspensionSource::Reseller)
        ->and($owner->can('unsuspend', $mailAccount))->toBeFalse()
        ->and($owner->can('delete', $mailAccount))->toBeFalse()
        ->and($reseller->can('unsuspend', $mailAccount))->toBeTrue();
});

test('a reseller suspension of a DNS record is the reseller\'s, so the owner can neither lift, change nor delete it (scan F52)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $dnsZone = DnsZone::factory()->for($node)->create();
    $dnsRecord = DnsRecord::factory()->for($dnsZone)->create();
    $owner = Membership::factory()->for($dnsZone->account)->owner()->create()->user;
    $reseller = resellerOwnerOf($dnsZone->account);

    app(SuspendDnsRecord::class)->handle($reseller, $dnsRecord);

    expect($dnsRecord->refresh()->suspension_source)->toBe(SuspensionSource::Reseller)
        ->and($owner->can('unsuspend', $dnsRecord))->toBeFalse()
        ->and($owner->can('update', $dnsRecord))->toBeFalse()
        ->and($owner->can('delete', $dnsRecord))->toBeFalse()
        ->and($reseller->can('delete', $dnsRecord))->toBeTrue();
});

test('an owner\'s own suspension of a mailbox or record still leaves it theirs to delete', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $dnsZone = DnsZone::factory()->for($node)->create();
    $dnsRecord = DnsRecord::factory()->for($dnsZone)->create();
    $owner = Membership::factory()->for($dnsZone->account)->owner()->create()->user;

    app(SuspendDnsRecord::class)->handle($owner, $dnsRecord);

    expect($dnsRecord->refresh()->suspension_source)->toBe(SuspensionSource::Manual)
        ->and($owner->can('update', $dnsRecord))->toBeTrue()
        ->and($owner->can('delete', $dnsRecord))->toBeTrue();
});

test('an owner cannot rename a web domain the provider suspended (scan F21)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    $webDomain = WebDomain::factory()->for($node)->create(['domain' => 'shop.example']);
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendWebDomain::class)->handle($admin, $webDomain);

    expect(fn () => app(UpdateWebDomain::class)->handle($owner, $webDomain->refresh(), ['domain' => 'old-shop.example']))
        ->toThrow(ValidationException::class);
    expect($webDomain->refresh()->domain)->toBe('shop.example');
});

test('an owner cannot rename a DNS zone the provider suspended (scan F21)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $dnsZone = DnsZone::factory()->for($node)->create(['domain' => 'zone.example']);
    $owner = Membership::factory()->for($dnsZone->account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendDnsZone::class)->handle($admin, $dnsZone);

    expect(fn () => app(UpdateDnsZone::class)->handle($owner, $dnsZone->refresh(), ['domain' => 'other.example']))
        ->toThrow(ValidationException::class);
    expect($dnsZone->refresh()->domain)->toBe('zone.example');
});

test('an owner cannot change a cron job the provider suspended, but can change one they suspended (scan F68)', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'scheduler.account-cron.v1']);
    $heldBack = CronJob::factory()->for($node)->create(['command' => 'abusive']);
    $ownSuspended = CronJob::factory()->for($node)->for($heldBack->account)->create(['command' => 'paused']);
    $owner = Membership::factory()->for($heldBack->account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(SuspendCronJob::class)->handle($admin, $heldBack);
    app(SuspendCronJob::class)->handle($owner, $ownSuspended);

    expect(fn () => app(UpdateCronJob::class)->handle($owner, $heldBack->refresh(), ['command' => 'true']))
        ->toThrow(ValidationException::class);
    expect($heldBack->refresh()->command)->toBe('abusive');

    app(UpdateCronJob::class)->handle($owner, $ownSuspended->refresh(), ['command' => 'resumed']);
    expect($ownSuspended->refresh()->command)->toBe('resumed');
});
