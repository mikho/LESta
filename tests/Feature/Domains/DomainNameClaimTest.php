<?php

use App\Models\Account;
use App\Models\DnsZone;
use App\Models\IpAllocation;
use App\Models\MailDomain;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\Package;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Two accounts on one node that serves web, mail and DNS. The first holds victim.example as a web
 * domain (with an alias), mail.example as a mail domain and zone.example as a DNS zone.
 *
 * @return array{0: User, 1: User, 2: Node}
 */
function holderAndNewcomer(): array
{
    $node = Node::factory()->create();

    foreach (['web.nginx.v1', 'mail.smtp-imap.v1', 'dns.bind9.v1'] as $capability) {
        NodeCapability::factory()->for($node)->create(['capability' => $capability]);
    }

    IpAllocation::factory()->for($node)->create();

    $package = Package::factory()->withLimit('web_domains', 5)->withLimit('mail_domains', 5)->withLimit('dns_zones', 5)->create();
    $holder = Account::factory()->for($package)->create();
    $newcomer = Account::factory()->for($package)->create();

    WebDomain::factory()->for($holder)->for($node)->create(['domain' => 'victim.example'])->aliases()->create(['alias' => 'alias.example']);
    MailDomain::factory()->for($holder)->for($node)->create(['domain' => 'mail.example']);
    DnsZone::factory()->for($holder)->for($node)->create(['domain' => 'zone.example']);

    return [
        Membership::factory()->for($holder)->owner()->create()->user,
        Membership::factory()->for($newcomer)->owner()->create()->user,
        $node,
    ];
}

test('another account cannot take a name, or a name under it, that an account already uses', function (string $route, array $data, string $field) {
    [, $newcomer] = holderAndNewcomer();

    $this->actingAs($newcomer)->post(route($route), $data)->assertSessionHasErrors($field);
})->with([
    'its web domain as a mail domain' => ['mail.store', ['domain' => 'victim.example'], 'domain'],
    'a name under its web domain as a mail domain' => ['mail.store', ['domain' => 'sub.victim.example'], 'domain'],
    'its web domain as a DNS zone' => ['dns.store', ['domain' => 'victim.example'], 'domain'],
    'a name under its web domain as a DNS zone' => ['dns.store', ['domain' => 'shop.victim.example'], 'domain'],
    'a name under its web domain as a web domain' => ['domains.store', ['domain' => 'www2.victim.example', 'ssl_mode' => 'none'], 'domain'],
    'a name under its web domain as an alias' => ['domains.store', ['domain' => 'mine.example', 'aliases' => ['www.victim.example'], 'ssl_mode' => 'none'], 'aliases.0'],
    'a name under its alias' => ['domains.store', ['domain' => 'x.alias.example', 'ssl_mode' => 'none'], 'domain'],
    'its mail domain as a web domain' => ['domains.store', ['domain' => 'mail.example', 'ssl_mode' => 'none'], 'domain'],
    'a name under its mail domain as a DNS zone' => ['dns.store', ['domain' => 'a.b.mail.example'], 'domain'],
    'its DNS zone as a mail domain' => ['mail.store', ['domain' => 'zone.example'], 'domain'],
    'a name under its DNS zone as a web domain' => ['domains.store', ['domain' => 'www.zone.example', 'ssl_mode' => 'none'], 'domain'],
]);

test('the account that holds a name can use it, and names under it, everywhere', function () {
    [$holder] = holderAndNewcomer();

    $this->actingAs($holder)->post(route('mail.store'), ['domain' => 'victim.example'])->assertSessionHasNoErrors();
    $this->actingAs($holder)->post(route('dns.store'), ['domain' => 'victim.example'])->assertSessionHasNoErrors();
    $this->actingAs($holder)->post(route('domains.store'), ['domain' => 'shop.victim.example', 'ssl_mode' => 'none'])->assertSessionHasNoErrors();

    expect(MailDomain::where('domain', 'victim.example')->exists())->toBeTrue()
        ->and(DnsZone::where('domain', 'victim.example')->exists())->toBeTrue()
        ->and(WebDomain::where('domain', 'shop.victim.example')->exists())->toBeTrue();
});

test('a name nobody holds is free, also when it only shares a top-level domain', function () {
    [, $newcomer] = holderAndNewcomer();

    $this->actingAs($newcomer)->post(route('mail.store'), ['domain' => 'other.example'])->assertSessionHasNoErrors();
    $this->actingAs($newcomer)->post(route('domains.store'), ['domain' => 'notvictim.example', 'ssl_mode' => 'none'])->assertSessionHasNoErrors();

    expect(MailDomain::where('domain', 'other.example')->exists())->toBeTrue()
        ->and(WebDomain::where('domain', 'notvictim.example')->exists())->toBeTrue();
});

test('a web domain or zone cannot be renamed onto another account\'s name', function () {
    [, $newcomer, $node] = holderAndNewcomer();
    $account = $newcomer->memberships()->first()->account;
    $webDomain = WebDomain::factory()->for($account)->for($node)->create(['domain' => 'mine.example']);
    $dnsZone = DnsZone::factory()->for($account)->for($node)->create(['domain' => 'mine.example']);

    $this->actingAs($newcomer)->put(route('domains.update', $webDomain), ['domain' => 'www.victim.example', 'ssl_mode' => 'none'])->assertSessionHasErrors('domain');
    $this->actingAs($newcomer)->put(route('dns.update', $dnsZone), ['domain' => 'sub.zone.example'])->assertSessionHasErrors('domain');

    expect($webDomain->refresh()->domain)->toBe('mine.example')
        ->and($dnsZone->refresh()->domain)->toBe('mine.example');
});

test('a public suffix is nobody\'s to claim', function (string $route, string $field) {
    [, $newcomer] = holderAndNewcomer();

    $this->actingAs($newcomer)->post(route($route), [$field => 'co.uk'])->assertSessionHasErrors($field);
})->with([
    'web domain' => ['domains.store', 'domain'],
    'mail domain' => ['mail.store', 'domain'],
    'DNS zone' => ['dns.store', 'domain'],
]);

test('a name under a public suffix is still free', function () {
    [, $newcomer] = holderAndNewcomer();

    $this->actingAs($newcomer)->post(route('mail.store'), ['domain' => 'shop.co.uk'])->assertSessionHasNoErrors();

    expect(MailDomain::query()->where('domain', 'shop.co.uk')->exists())->toBeTrue();
});

test('another account cannot take a parent of a name an account already uses', function (string $route, array $data) {
    [$holder, $newcomer, $node] = holderAndNewcomer();
    WebDomain::factory()->for($holder->memberships()->first()->account)->for($node)->create(['domain' => 'shop.parent.example']);

    $this->actingAs($newcomer)->post(route($route), $data)->assertSessionHasErrors('domain');

    expect(DnsZone::where('domain', 'parent.example')->exists())->toBeFalse()
        ->and(MailDomain::where('domain', 'parent.example')->exists())->toBeFalse()
        ->and(WebDomain::where('domain', 'parent.example')->exists())->toBeFalse();
})->with([
    'as a DNS zone' => ['dns.store', ['domain' => 'parent.example']],
    'as a mail domain' => ['mail.store', ['domain' => 'parent.example']],
    'as a web domain' => ['domains.store', ['domain' => 'parent.example', 'ssl_mode' => 'none']],
]);

test('a parent claim by another account cannot lock the holder out of its own name', function () {
    [$holder, $newcomer, $node] = holderAndNewcomer();
    $webDomain = WebDomain::factory()->for($holder->memberships()->first()->account)->for($node)->create(['domain' => 'shop.parent.example']);

    $this->actingAs($newcomer)->post(route('dns.store'), ['domain' => 'parent.example'])->assertSessionHasErrors('domain');
    $this->actingAs($holder)->put(route('domains.update', $webDomain), ['domain' => 'shop.parent.example', 'ssl_mode' => 'none'])->assertSessionHasNoErrors();

    expect(DnsZone::where('domain', 'parent.example')->exists())->toBeFalse();
});

test('a claim waits only for claims of related names, not for every claim on the platform', function () {
    Sleep::fake(syncWithCarbon: true);
    [, $newcomer] = holderAndNewcomer();
    $inProgress = Cache::lock('domain-name-claims:busy.example', 30);
    $inProgress->get();

    $this->actingAs($newcomer)->post(route('dns.store'), ['domain' => 'shop.busy.example'])->assertStatus(503);
    $this->actingAs($newcomer)->post(route('dns.store'), ['domain' => 'quiet.example'])->assertSessionHasNoErrors();

    $inProgress->release();

    expect(DnsZone::where('domain', 'shop.busy.example')->exists())->toBeFalse()
        ->and(DnsZone::where('domain', 'quiet.example')->exists())->toBeTrue();
});

test('a customer cannot hold a DNS zone for, under or above a server name of the platform', function (string $domain) {
    config(['app.url' => 'https://panel.provider.example', 'provisioning.dns_nameservers' => ['ns1.dns-provider.example', 'ns2.dns-provider.example']]);
    [, $newcomer, $node] = holderAndNewcomer();
    $node->update(['hostname' => 'node1.fleet.example', 'mail_hostname' => 'mx.mailhost.example']);

    $this->actingAs($newcomer)->post(route('dns.store'), ['domain' => $domain])->assertSessionHasErrors('domain');

    expect(DnsZone::where('domain', $domain)->exists())->toBeFalse();
})->with([
    'the panel host' => 'panel.provider.example',
    'the panel host\'s parent' => 'provider.example',
    'a name server' => 'ns1.dns-provider.example',
    'a name under a name server' => 'x.ns2.dns-provider.example',
    'a node host name' => 'node1.fleet.example',
    'a node host name\'s parent' => 'fleet.example',
    'a node mail host name' => 'mx.mailhost.example',
]);
