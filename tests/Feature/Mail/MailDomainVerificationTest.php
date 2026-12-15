<?php

use App\Actions\Mail\VerifyMailDomain;
use App\Enums\ProvisioningVerb;
use App\Enums\SslMode;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\MailDomain;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\Package;
use App\Models\ProvisioningOperation;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{0: Account, 1: User, 2: Node}
 */
function mailOwner(): array
{
    $account = Account::factory()->for(Package::factory()->withLimit('mail_domains', 5))->create();
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'mail.smtp-imap.v1']);

    return [$account, Membership::factory()->for($account)->owner()->create()->user, $node];
}

/**
 * The public resolver answers with these TXT values.
 *
 * @param  list<string>  $values
 */
function resolverAnswers(array $values): void
{
    Http::fake(['*' => Http::response([
        'Status' => 0,
        'Answer' => array_map(fn (string $value): array => ['name' => 'x', 'type' => 16, 'data' => '"'.$value.'"'], $values),
    ])]);
}

test('a new mail domain waits for proof and goes to the node as suspended', function () {
    [, $owner] = mailOwner();

    $this->actingAs($owner)->post(route('mail.store'), ['domain' => 'unproven.example'])->assertRedirect(route('mail.index'));

    $mailDomain = MailDomain::query()->where('domain', 'unproven.example')->sole();

    expect($mailDomain->isVerified())->toBeFalse()
        ->and($mailDomain->verification_token)->toHaveLength(40)
        ->and($mailDomain->toProvisioningPayload()['suspended'])->toBeTrue()
        ->and(ProvisioningOperation::query()->sole()->payload['suspended'])->toBeTrue();
});

test('holding the name as a web domain is not proof without a certificate', function () {
    [$account, $owner, $node] = mailOwner();
    WebDomain::factory()->for($account)->for($node)->create(['domain' => 'site.example']);

    $this->actingAs($owner)->post(route('mail.store'), ['domain' => 'site.example']);

    expect(MailDomain::query()->sole()->isVerified())->toBeFalse();
});

test('a web domain with a certificate proves the name and names under it', function () {
    [$account, $owner, $node] = mailOwner();
    WebDomain::factory()->for($account)->for($node)->create(['domain' => 'site.example', 'ssl_mode' => SslMode::LetsEncrypt, 'certificate_issued_at' => now()]);

    $this->actingAs($owner)->post(route('mail.store'), ['domain' => 'news.site.example']);

    $mailDomain = MailDomain::query()->sole();

    expect($mailDomain->isVerified())->toBeTrue()
        ->and($mailDomain->toProvisioningPayload()['suspended'])->toBeFalse();
});

test('another account\'s certificate proves nothing', function () {
    [, $owner, $node] = mailOwner();
    WebDomain::factory()->for($node)->create(['domain' => 'theirs.example', 'ssl_mode' => SslMode::LetsEncrypt, 'certificate_issued_at' => now()]);

    expect(MailDomain::accountProvesControl($owner->memberships()->first()->account, 'theirs.example'))->toBeFalse();
});

test('the matching TXT record verifies the domain and sends it to the node', function () {
    [$account, , $node] = mailOwner();
    $mailDomain = MailDomain::factory()->for($account)->for($node)->unverified()->create(['domain' => 'proof.example']);
    resolverAnswers(['v=spf1 -all', $mailDomain->verificationRecordValue()]);

    expect(app(VerifyMailDomain::class)->check($mailDomain))->toBeTrue();

    $operation = ProvisioningOperation::query()->sole();

    expect($mailDomain->refresh()->isVerified())->toBeTrue()
        ->and($operation->operation)->toBe(ProvisioningVerb::Update)
        ->and($operation->payload['suspended'])->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'mail_domain.verified')->sole()->metadata)->toBe(['method' => 'dns']);

    Http::assertSent(fn ($request) => $request['name'] === '_lesta-verify.proof.example' && $request['type'] === 'TXT');
});

test('a wrong record, no record and a resolver failure leave the domain waiting', function (Closure $fake) {
    [$account, , $node] = mailOwner();
    $mailDomain = MailDomain::factory()->for($account)->for($node)->unverified()->create();
    $fake();

    expect(app(VerifyMailDomain::class)->check($mailDomain))->toBeFalse()
        ->and($mailDomain->refresh()->isVerified())->toBeFalse()
        ->and(ProvisioningOperation::query()->count())->toBe(0);
})->with([
    'another value' => [fn () => resolverAnswers(['lesta-verify=someoneelse'])],
    'no answer' => [fn () => resolverAnswers([])],
    'resolver error' => [fn () => Http::fake(['*' => Http::response('', 500)])],
]);

test('the owner checks now from the edit page, which shows the record', function () {
    [$account, $owner, $node] = mailOwner();
    $mailDomain = MailDomain::factory()->for($account)->for($node)->unverified()->create(['domain' => 'proof.example']);

    $this->actingAs($owner)->get(route('mail.edit', $mailDomain))->assertInertia(fn (Assert $page) => $page
        ->where('mailDomain.verified', false)
        ->where('mailDomain.verification_record.name', '_lesta-verify.proof.example')
        ->where('mailDomain.verification_record.value', $mailDomain->verificationRecordValue()));

    resolverAnswers([$mailDomain->verificationRecordValue()]);

    $this->actingAs($owner)->post(route('mail.verify', $mailDomain))->assertRedirect();

    expect($mailDomain->refresh()->isVerified())->toBeTrue();
});

test('someone outside the account cannot trigger the check', function () {
    [$account, , $node] = mailOwner();
    $mailDomain = MailDomain::factory()->for($account)->for($node)->unverified()->create();
    Http::fake();

    $this->actingAs(User::factory()->create())->post(route('mail.verify', $mailDomain))->assertForbidden();

    Http::assertNothingSent();
});

test('the scheduled command verifies waiting domains and skips old ones', function () {
    [$account, , $node] = mailOwner();
    $fresh = MailDomain::factory()->for($account)->for($node)->unverified()->create(['verification_token' => 'aaa']);
    $old = MailDomain::factory()->for($account)->for($node)->unverified()->create(['verification_token' => 'aaa', 'created_at' => now()->subDays(31)]);
    resolverAnswers(['lesta-verify=aaa']);

    $this->artisan('mail:verify-domains')->assertSuccessful();

    expect($fresh->refresh()->isVerified())->toBeTrue()
        ->and($old->refresh()->isVerified())->toBeFalse();
});

test('a provider approves a domain by hand', function () {
    [$account, , $node] = mailOwner();
    $mailDomain = MailDomain::factory()->for($account)->for($node)->unverified()->create(['domain' => 'byhand.example']);
    Http::fake();

    $this->artisan('mail:verify-domains', ['--approve' => 'byhand.example'])->assertSuccessful();

    expect($mailDomain->refresh()->isVerified())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'mail_domain.verified')->sole()->metadata)->toBe(['method' => 'manual']);

    Http::assertNothingSent();
});
