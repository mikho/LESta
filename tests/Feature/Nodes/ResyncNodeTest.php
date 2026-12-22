<?php

use App\Actions\Nodes\ResyncNode;
use App\Enums\WebServer;
use App\Models\AccountNodeIdentity;
use App\Models\AuditEvent;
use App\Models\CronJob;
use App\Models\DnsZone;
use App\Models\MailAccount;
use App\Models\MailDomain;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\ProvisioningOperation;
use App\Models\TenantDatabase;
use App\Models\WebDomain;

test('resync dispatches a real update for a web domain, a dns zone, and a cron job on the node', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'scheduler.account-cron.v1']);

    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $dnsZone = DnsZone::factory()->for($node)->create();
    $cronJob = CronJob::factory()->for($node)->create();

    app(ResyncNode::class)->handleSystemInitiated($node);

    expect(ProvisioningOperation::where('provisionable_type', $webDomain->getMorphClass())->where('provisionable_id', $webDomain->id)->where('operation', 'update')->exists())->toBeTrue()
        ->and(ProvisioningOperation::where('provisionable_type', $dnsZone->getMorphClass())->where('provisionable_id', $dnsZone->id)->where('operation', 'update')->exists())->toBeTrue()
        ->and(ProvisioningOperation::where('provisionable_type', $cronJob->getMorphClass())->where('provisionable_id', $cronJob->id)->where('operation', 'update')->exists())->toBeTrue();

    expect($webDomain->refresh()->desired_state_version)->toBe(2)
        ->and($dnsZone->refresh()->desired_state_version)->toBe(2)
        ->and($cronJob->refresh()->desired_state_version)->toBe(2);
});

test('resync renders an Apache site behind nginx again on Apache, nginx and its PHP pool', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'web.apache.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'web.php-fpm.v1']);

    $webDomain = WebDomain::factory()->for($node)->create(['web_server' => WebServer::Apache, 'php_version' => '8.4']);
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);

    app(ResyncNode::class)->handleWebDomains($node);

    $sent = ProvisioningOperation::where('provisionable_type', $webDomain->getMorphClass())
        ->where('provisionable_id', $webDomain->id)
        ->where('operation', 'update')
        ->orderBy('id')
        ->pluck('capability')
        ->all();

    expect($sent)->toBe(['web.apache.v1', 'web.nginx.v1', 'web.php-fpm.v1']);
});

test('resync dispatches an update for every mail domain on the node, embedding every account own real current password', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'mail.smtp-imap.v1']);

    $mailDomain = MailDomain::factory()->for($node)->create();
    $accountA = MailAccount::factory()->for($mailDomain)->create(['local_part' => 'sales', 'password' => 'a-real-current-password']);
    $accountB = MailAccount::factory()->for($mailDomain)->create(['local_part' => 'support', 'password' => 'another-real-current-password']);

    app(ResyncNode::class)->handleSystemInitiated($node);

    $operation = ProvisioningOperation::where('provisionable_type', $mailDomain->getMorphClass())
        ->where('provisionable_id', $mailDomain->id)
        ->where('operation', 'update')
        ->first();

    expect($operation)->not->toBeNull();

    $byLocalPart = collect($operation->payload['accounts'])->keyBy('local_part');

    expect($byLocalPart['sales']['password'])->toBe('a-real-current-password')
        ->and($byLocalPart['support']['password'])->toBe('another-real-current-password');
});

test('resync never touches a resource belonging to a different node', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);

    $otherNode = Node::factory()->create();
    $otherZone = DnsZone::factory()->for($otherNode)->create();

    app(ResyncNode::class)->handleSystemInitiated($node);

    expect(ProvisioningOperation::where('provisionable_type', $otherZone->getMorphClass())
        ->where('provisionable_id', $otherZone->id)
        ->exists())->toBeFalse();
});

test('resync records one system-initiated audit event with no attributed actor', function () {
    $node = Node::factory()->create();

    app(ResyncNode::class)->handleSystemInitiated($node);

    expect(AuditEvent::where('action', 'node.resynced')
        ->where('auditable_id', $node->id)
        ->whereNull('actor_id')
        ->exists())->toBeTrue();
});

test('resync skips a web domain whose account has no identity on the node and still resyncs the rest', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);

    $orphanedDomain = WebDomain::factory()->for($node)->create();
    $healthyDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($healthyDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$healthyDomain->account_id]);
    $dnsZone = DnsZone::factory()->for($node)->create();

    app(ResyncNode::class)->handleSystemInitiated($node);

    expect($orphanedDomain->refresh()->desired_state_version)->toBe(1)
        ->and(ProvisioningOperation::where('provisionable_id', $orphanedDomain->id)->where('provisionable_type', $orphanedDomain->getMorphClass())->where('operation', 'update')->exists())->toBeFalse()
        ->and($healthyDomain->refresh()->desired_state_version)->toBe(2)
        ->and($dnsZone->refresh()->desired_state_version)->toBe(2);
});

test('lesta:nodes:resync-web-domains renders every web domain again and nothing else', function () {
    $node = Node::factory()->create();
    $node->completeEnrollment('1', '1.0.102');
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);

    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $dnsZone = DnsZone::factory()->for($node)->create();

    $this->artisan('lesta:nodes:resync-web-domains')->assertSuccessful();

    expect($webDomain->refresh()->desired_state_version)->toBe(2)
        ->and($dnsZone->refresh()->desired_state_version)->toBe(1)
        ->and(AuditEvent::where('action', 'node.web_domains_resynced')->count())->toBe(1);

    $this->artisan('lesta:nodes:resync-web-domains', ['--node' => ['00000000-0000-4000-8000-000000000000']])->assertFailed();
});

test('a resync sends a PHP site\'s pool again too, and none for a site without PHP', function () {
    $node = Node::factory()->create();
    $node->completeEnrollment('1', '1.0.103');
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'web.php-fpm.v1']);

    $withPhp = WebDomain::factory()->for($node)->create(['php_version' => '8.4']);
    $withoutPhp = WebDomain::factory()->for($node)->create(['php_version' => null]);

    foreach ([$withPhp, $withoutPhp] as $webDomain) {
        AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    }

    $this->artisan('lesta:nodes:resync-web-domains')->assertSuccessful();

    $pools = fn (WebDomain $webDomain) => ProvisioningOperation::where('provisionable_id', $webDomain->id)
        ->where('provisionable_type', $webDomain->getMorphClass())
        ->where('capability', 'web.php-fpm.v1')
        ->where('operation', 'update')
        ->count();

    expect($pools($withPhp))->toBe(1)->and($pools($withoutPhp))->toBe(0);
});

test('lesta:nodes:resync-databases sends every database an update without a password, and nothing else', function () {
    $node = Node::factory()->create();
    $node->completeEnrollment('1', '1.0.105');
    NodeCapability::factory()->for($node)->create(['capability' => 'database.tenant.v1']);
    NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $bareNode = Node::factory()->create();
    $bareNode->completeEnrollment('2', '1.0.105');

    $tenantDatabase = TenantDatabase::factory()->for($node)->create();
    $dnsZone = DnsZone::factory()->for($node)->create();

    $this->artisan('lesta:nodes:resync-databases')->assertSuccessful();

    $operation = ProvisioningOperation::where('provisionable_id', $tenantDatabase->id)->where('provisionable_type', $tenantDatabase->getMorphClass())->sole();

    expect($tenantDatabase->refresh()->desired_state_version)->toBe(2)
        ->and($operation->operation->value)->toBe('update')
        ->and($operation->payload)->not->toHaveKey('password')
        ->and($dnsZone->refresh()->desired_state_version)->toBe(1)
        ->and(AuditEvent::where('action', 'node.tenant_databases_resynced')->count())->toBe(1);
});
