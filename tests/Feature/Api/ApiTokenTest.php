<?php

use App\Enums\RoleScope;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Role;
use Illuminate\Support\Facades\RateLimiter;

function confirmedSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

test('an account owner creates a token that is shown once and stored only as a hash', function () {
    $membership = Membership::factory()->owner()->create();
    $owner = $membership->user;

    $response = $this->actingAs($owner)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'Deploy script',
        'abilities' => ['web:read', 'dns:write'],
        'account_id' => $membership->account_id,
        'expires_in_days' => 30,
    ]);

    $response->assertRedirect(route('api-tokens.index'));

    $plaintext = session('inertia.flash_data.createdToken') ?? collect(session()->all())->flatten()->first(fn ($value) => is_string($value) && str_starts_with($value, ApiToken::PREFIX));
    $token = ApiToken::query()->sole();

    expect($plaintext)->toStartWith(ApiToken::PREFIX)
        ->and($token->token_hash)->toBe(ApiToken::hashToken($plaintext))
        ->and($token->abilities)->toBe(['web:read', 'dns:write'])
        ->and($token->account_id)->toBe($membership->account_id)
        ->and($token->expires_at->isSameDay(now()->addDays(30)))->toBeTrue()
        ->and(AuditEvent::where('action', 'api_token.created')->where('auditable_id', $token->id)->exists())->toBeTrue();
});

test('creating a token needs the password again', function () {
    $owner = Membership::factory()->owner()->create()->user;

    $this->actingAs($owner)->post(route('api-tokens.store'), [
        'name' => 'x', 'abilities' => ['web:read'], 'expires_in_days' => 30,
    ])->assertRedirect(route('password.confirm'));

    expect(ApiToken::query()->count())->toBe(0);
});

test('an account member who is not an owner cannot have tokens', function () {
    $member = Membership::factory()->member()->create()->user;

    $this->actingAs($member)->withSession(confirmedSession())->get(route('api-tokens.index'))->assertForbidden();
    $this->actingAs($member)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'x', 'abilities' => ['web:read'], 'expires_in_days' => 30,
    ])->assertForbidden();
});

test('a token can never be wider than its user', function () {
    $owner = Membership::factory()->owner()->create()->user;
    $foreign = Account::factory()->create();

    $this->actingAs($owner)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'x', 'abilities' => ['admin:read'], 'expires_in_days' => 30,
    ])->assertSessionHasErrors('abilities');

    $this->actingAs($owner)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'x', 'abilities' => ['web:read'], 'account_id' => $foreign->id, 'expires_in_days' => 30,
    ])->assertSessionHasErrors('account_id');

    $this->actingAs($owner)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'x', 'abilities' => ['web:read'], 'expires_in_days' => ApiToken::MAX_DAYS + 1,
    ])->assertSessionHasErrors('expires_in_days');

    expect(ApiToken::query()->count())->toBe(0);
});

test('the API answers as the token user and refuses missing, invalid and expired tokens', function () {
    $owner = Membership::factory()->owner()->create()->user;
    ApiToken::factory()->for($owner)->withPlaintext('lesta_good')->create(['name' => 'ci']);
    ApiToken::factory()->for($owner)->withPlaintext('lesta_old')->expired()->create();

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_good'])
        ->assertOk()
        ->assertJsonPath('data.email', $owner->email)
        ->assertJsonPath('data.token.name', 'ci')
        ->assertJsonMissingPath('data.token.token_hash');

    $this->getJson('/api/v1/user')->assertUnauthorized();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_wrong'])->assertUnauthorized();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_old'])->assertUnauthorized();
    $this->getJson('/api/v1/user?token=lesta_good')->assertUnauthorized();

    expect(ApiToken::query()->where('name', 'ci')->value('last_used_at'))->not->toBeNull();
});

test('failed tokens from one address are refused before any lookup after 30 a minute', function () {
    RateLimiter::clear('api-auth-failures:127.0.0.1');

    foreach (range(1, 30) as $attempt) {
        $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_guess'.$attempt])->assertUnauthorized();
    }

    $owner = Membership::factory()->owner()->create()->user;
    ApiToken::factory()->for($owner)->withPlaintext('lesta_good')->create();

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_good'])->assertTooManyRequests();
});

test('the accounts list holds what the user reaches and nothing else', function () {
    $mine = Membership::factory()->owner()->create();
    $owner = $mine->user;
    $managed = Account::factory()->create(['reseller_account_id' => $mine->account_id]);
    Account::factory()->create();

    ApiToken::factory()->for($owner)->withPlaintext('lesta_all')->create();
    ApiToken::factory()->for($owner)->withPlaintext('lesta_one')->create(['account_id' => $managed->id]);

    $ids = collect($this->getJson('/api/v1/accounts', ['Authorization' => 'Bearer lesta_all'])->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$mine->account->public_id, $managed->public_id])->sort()->values()->all());

    $this->getJson('/api/v1/accounts', ['Authorization' => 'Bearer lesta_one'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $managed->public_id)
        ->assertJsonPath('data.0.reseller_account_id', $mine->account->public_id)
        ->assertJsonPath('data.0.is_owner', true);
});

test('only the token user revokes it, and a revoked token stops working', function () {
    $owner = Membership::factory()->owner()->create()->user;
    $other = Membership::factory()->owner()->create()->user;
    $token = ApiToken::factory()->for($owner)->withPlaintext('lesta_mine')->create();

    $this->actingAs($other)->delete(route('api-tokens.destroy', $token))->assertForbidden();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_mine'])->assertOk();

    $this->actingAs($owner)->delete(route('api-tokens.destroy', $token))->assertRedirect(route('api-tokens.index'));

    expect(AuditEvent::where('action', 'api_token.revoked')->where('auditable_id', $token->id)->exists())->toBeTrue();

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_mine'])->assertUnauthorized();
});

test('a token stops working once its user loses the role it was created with', function () {
    $membership = Membership::factory()->owner()->create();
    ApiToken::factory()->for($membership->user)->withPlaintext('lesta_owner')->create();
    ApiToken::factory()->for($membership->user)->withPlaintext('lesta_restricted')->create(['account_id' => $membership->account_id]);

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_owner'])->assertOk();

    // No longer an owner of anything: tokens are no longer for this user at all.
    $membership->forceFill(['role_id' => Role::query()->firstOrCreate(['name' => 'member'], ['scope' => RoleScope::Account])->id])->save();

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_owner'])->assertUnauthorized();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_restricted'])->assertUnauthorized();
});

test('a token restricted to an account stops working when its user no longer owns that account', function () {
    $user = Membership::factory()->owner()->create()->user;
    $other = Membership::factory()->owner()->create();
    ApiToken::factory()->for($user)->withPlaintext('lesta_elsewhere')->create(['account_id' => $other->account_id]);

    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_elsewhere'])->assertUnauthorized();
});

test('a token created from the form, where the number of days arrives as text, gets its expiry', function () {
    $membership = Membership::factory()->owner()->create();

    $this->actingAs($membership->user)->withSession(confirmedSession())->post(route('api-tokens.store'), [
        'name' => 'From the form',
        'abilities' => ['web:read'],
        'expires_in_days' => '90',
    ])->assertRedirect(route('api-tokens.index'));

    expect(ApiToken::query()->sole()->expires_at->isSameDay(now()->addDays(90)))->toBeTrue();
});

test('changing the password revokes every API token of the user', function () {
    $owner = Membership::factory()->owner()->create()->user;
    ApiToken::factory()->for($owner)->withPlaintext('lesta_before_change')->create();

    $this->actingAs($owner)->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'a-new-long-password-1',
        'password_confirmation' => 'a-new-long-password-1',
    ])->assertSessionHasNoErrors();

    expect($owner->apiTokens()->count())->toBe(0);
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_before_change'])->assertUnauthorized();
});

test('an administrator token works in the two-factor grace period and not after it until two-factor is on', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    ApiToken::factory()->for($admin)->withPlaintext('lesta_staff')->create();

    $admin->forceFill(['two_factor_grace_until' => now()->addDay()])->save();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_staff'])->assertOk();

    $admin->forceFill(['two_factor_grace_until' => now()->subMinute()])->save();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_staff'])
        ->assertUnauthorized()
        ->assertJsonPath('type', 'urn:lesta:problem:two-factor-required');

    $admin->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $this->getJson('/api/v1/user', ['Authorization' => 'Bearer lesta_staff'])->assertOk();
});
