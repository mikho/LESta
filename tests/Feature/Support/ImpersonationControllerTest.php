<?php

use App\Enums\RoleScope;
use App\Http\Middleware\LimitsImpersonation;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\NodeAdminGrant;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

test('an admin with permission can start impersonation and lands on the dashboard', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123'])
        ->assertRedirect(route('dashboard'));

    expect(auth()->id())->toBe($membership->user_id)
        ->and(AuditEvent::where('action', 'impersonation.started')->where('auditable_id', $membership->id)->exists())->toBeTrue();
});

test('starting impersonation requires a reason', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->post(route('impersonation.store', $membership), [])
        ->assertSessionHasErrors('reason');
});

test('a user without memberships.impersonate is denied', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->owner()->create();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123'])
        ->assertForbidden();

    expect(auth()->id())->toBe($user->id);
});

test('impersonating a platform-scope membership is denied even for an admin', function () {
    $platformMembership = Membership::factory()->providerAdmin()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->post(route('impersonation.store', $platformMembership), ['reason' => 'invalid target'])
        ->assertForbidden();
});

test('stopping impersonation restores the admin session and returns to the accounts index', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123']);

    $this->delete(route('impersonation.destroy'))
        ->assertRedirect(route('accounts.index'));

    expect(auth()->id())->toBe($admin->id)
        ->and(AuditEvent::where('action', 'impersonation.ended')->exists())->toBeTrue();
});

test('impersonating and stopping never records a sign-in for either user', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123']);
    $this->delete(route('impersonation.destroy'));

    expect($admin->fresh()->last_login_at)->toBeNull()
        ->and($membership->user->fresh()->last_login_at)->toBeNull();
});

/**
 * Starts impersonating a fresh customer as a fresh admin and returns both.
 *
 * @return array{0: User, 1: Membership}
 */
function impersonatingACustomer(): array
{
    $membership = Membership::factory()->for(Account::factory())->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    test()->actingAs($admin)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123'])
        ->assertRedirect(route('dashboard'));

    return [$admin, $membership];
}

test('while signed in as a customer, the account security settings, tokens and webhooks are refused', function () {
    impersonatingACustomer();

    $this->get(route('security.edit'))->assertForbidden();
    $this->get(route('api-tokens.index'))->assertForbidden();
    $this->post(route('api-tokens.store'), ['name' => 'x'])->assertForbidden();
    $this->post(route('webhooks.store'), [])->assertForbidden();
    $this->patch(route('profile.update'), ['name' => 'x', 'email' => 'taken-over@example.com'])->assertForbidden();
    $this->put(route('user-password.update'), [])->assertForbidden();
    $this->post(route('two-factor.enable'))->assertForbidden();
    $this->get(route('profile.export'))->assertForbidden();
    $this->put(route('domains.update-ssh-key', WebDomain::factory()->for(Account::query()->firstOrFail())->create()), ['ssh_public_key' => ''])->assertForbidden();
    $this->post(route('accounts.memberships.store', Account::query()->firstOrFail()), ['name' => 'x', 'email' => 'x@example.com', 'role' => 'owner'])->assertForbidden();

    $this->get(route('dashboard'))->assertOk();
});

test('stopping after the admin changed their password signs the session out', function () {
    $membership = Membership::factory()->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123']);
    $admin->forceFill(['password' => 'a-new-password-1'])->save();

    $this->delete(route('impersonation.destroy'));

    $this->assertGuest();
    expect(AuditEvent::where('action', 'impersonation.ended')->exists())->toBeTrue();
});

test('a password change of the admin ends the impersonation on the next request, signed in as nobody (scan F55)', function () {
    [$admin] = impersonatingACustomer();
    $admin->forceFill(['password' => 'a-new-password-1'])->save();

    $this->get(route('dashboard'))->assertRedirect(route('accounts.index'));

    $this->assertGuest();
});

test('signing out the admin\'s other sessions also ends a session parked in an impersonation (scan F37)', function () {
    [$admin] = impersonatingACustomer();
    // What SecurityController::destroyOtherSessions does, from the admin's other browser.
    $admin->forceFill(['remember_token' => Str::random(60)])->save();

    $this->delete(route('impersonation.destroy'));

    $this->assertGuest();
});

test('losing memberships.impersonate ends the impersonation on the next request (scan F55)', function () {
    $membership = Membership::factory()->for(Account::factory())->owner()->create();
    $role = Role::factory()->create(['scope' => RoleScope::Platform]);
    $permission = Permission::query()->firstOrCreate(['name' => 'memberships.impersonate']);
    $role->permissions()->attach($permission->id);
    $support = Membership::factory()->create(['account_id' => null, 'role_id' => $role->id])->user;

    $this->actingAs($support)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123'])
        ->assertRedirect(route('dashboard'));

    $role->permissions()->detach($permission->id);

    $this->get(route('dashboard'))->assertRedirect(route('accounts.index'));

    expect(auth()->id())->toBe($support->id)
        ->and(session()->has('impersonator_id'))->toBeFalse();
});

test('logging out while signed in as a customer ends the impersonation and keeps the customer\'s remembered devices', function () {
    $membership = Membership::factory()->owner()->create();
    $membership->user->forceFill(['remember_token' => 'customer-remember-token'])->save();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123']);
    $this->post(route('logout'));

    $this->assertGuest();
    expect(AuditEvent::where('action', 'impersonation.ended')->exists())->toBeTrue()
        ->and($membership->user->refresh()->remember_token)->toBe('customer-remember-token');
});

test('the admin password confirmation does not carry over into the customer session', function () {
    $membership = Membership::factory()->for(Account::factory())->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123']);

    expect(session()->has('auth.password_confirmed_at'))->toBeFalse();
});

test('signing in as a customer ends on its own after an hour', function () {
    [$admin] = impersonatingACustomer();

    $this->travel(61)->minutes();

    $this->get(route('dashboard'))->assertRedirect(route('accounts.index'));

    expect(auth()->id())->toBe($admin->id)
        ->and(session()->has('impersonator_id'))->toBeFalse();
});

test('what is done while signed in as a customer names the admin in the audit log', function () {
    [$admin, $membership] = impersonatingACustomer();

    $event = AuditEvent::create([
        'actor_type' => $membership->user->getMorphClass(),
        'actor_id' => $membership->user_id,
        'auditable_type' => $membership->getMorphClass(),
        'auditable_id' => $membership->id,
        'action' => 'test.changed',
        'correlation_id' => (string) Str::uuid(),
        'metadata' => ['field' => 'value'],
    ]);

    expect($event->metadata)->toBe(['field' => 'value', 'impersonator_id' => $admin->id]);
});

test('a user who holds a node grant or belongs to a reseller account cannot be impersonated', function (string $kind) {
    $membership = Membership::factory()->for(Account::factory())->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    match ($kind) {
        'node grant' => NodeAdminGrant::factory()->create(['user_id' => $membership->user_id]),
        'reseller' => Account::factory()->create(['reseller_account_id' => $membership->account_id]),
        'the admin' => $membership->forceFill(['user_id' => $admin->id])->save(),
    };

    $this->actingAs($admin)
        ->post(route('impersonation.store', $membership), ['reason' => 'support ticket #123'])
        ->assertForbidden();

    expect(auth()->id())->toBe($admin->id);
})->with(['node grant', 'reseller', 'the admin']);

// Audit A-06 (2026-12-17): a deny list missed nine routes that hand the customer's mail, databases,
// files and backups to the administrator. Impersonation is now an allow list.
test('while signed in as a customer, routes that hand over the customer\'s data are closed', function (string $route) {
    expect(LimitsImpersonation::allows($route))->toBeFalse();
})->with([
    'mail.accounts.rotate-password', 'mail.accounts.update', 'tenant-databases.rotate-password',
    'tenant-databases.users.store', 'tenant-databases.users.rotate-password', 'domains.files.index',
    'domains.files.update', 'account-backups.destination', 'account-backups.copy',
    'account-backups.import.begin', 'accounts.memberships.destroy',
    // On neither list: closed until someone decides.
    'nodes.index', 'some-future.route',
]);

test('while signed in as a customer, the hosting itself stays open', function (string $route) {
    expect(LimitsImpersonation::allows($route))->toBeTrue();
})->with(['dashboard', 'domains.edit', 'dns.records.store', 'mail.accounts.store', 'cron-jobs.update', 'account-backups.store', 'impersonation.destroy', 'logout']);

test('every route the middleware lets through while impersonating is meant to be', function () {
    $open = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->getName())
        // The passkey metadata file every browser reads is public.
        ->filter(fn (?string $name) => $name !== null && $name !== 'well-known.passkeys' && LimitsImpersonation::allows($name))
        ->filter(fn (string $name) => Str::is(['*password*', '*token*', '*webhook*', '*passkey*', '*two-factor*', '*download*', '*export*', '*webmail*', '*adminer*', '*ssh-key*', '*files.*', '*destination*', '*copy*'], $name))
        ->values()
        ->all();

    expect($open)->toBe([]);
});

test('while signed in as a customer, the file manager is refused over HTTP', function () {
    impersonatingACustomer();

    $webDomain = WebDomain::factory()->for(Account::query()->firstOrFail())->create();

    $this->get(route('domains.files.index', $webDomain))->assertForbidden();
    $this->get(route('domains.edit', $webDomain))->assertOk();
});
