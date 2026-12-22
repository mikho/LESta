<?php

use App\Models\Membership;
use App\Models\NodeAdminGrant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

test('a new platform user gets a grace period and sees the deadline', function () {
    $this->freezeSecond();
    $admin = Membership::factory()->providerAdmin()->create()->user->refresh();

    expect($admin->two_factor_grace_until->equalTo(now()->addDays(7)))->toBeTrue();

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.two_factor_deadline', ['at' => now()->addDays(7)->toIso8601String(), 'passed' => false]));
});

test('after the grace period a platform user without two-factor authentication reaches only the setup pages', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $admin->forceFill(['two_factor_grace_until' => now()->subMinute()])->save();

    $this->actingAs($admin)->get(route('dashboard'))->assertRedirect(route('security.edit'));
    $this->actingAs($admin)->post(route('accounts.store'), [])->assertRedirect(route('security.edit'));
    $this->actingAs($admin)->getJson(route('dashboard'))->assertForbidden();
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->get(route('security.edit'))->assertOk();
    $this->actingAs($admin)->get(route('profile.edit'))->assertOk();
});

test('with two-factor authentication on, or as a customer, nothing is asked', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $admin->forceFill(['two_factor_grace_until' => now()->subMinute(), 'two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
    $customer = Membership::factory()->owner()->create()->user;

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.two_factor_deadline', null));
    $this->actingAs($customer)->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('auth.two_factor_deadline', null));
});

test('remember me is not honoured for a platform user, and is for a customer', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $customer = Membership::factory()->owner()->create()->user;
    $recaller = Auth::guard('web')->getRecallerName();

    $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password', 'remember' => 'on'])->assertCookieMissing($recaller);
    $this->assertAuthenticatedAs($admin);

    $this->post(route('logout'));
    $this->post(route('login.store'), ['email' => $customer->email, 'password' => 'password', 'remember' => 'on'])->assertCookie($recaller);
    $this->assertAuthenticatedAs($customer);
});

test('signing out everywhere else removes the other session rows and the remember token', function () {
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['remember_token' => 'old-token']);
    $other = User::factory()->create();
    $row = fn (string $id, User $of): array => ['id' => $id, 'user_id' => $of->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'test', 'payload' => '', 'last_activity' => time()];
    DB::table('sessions')->insert([$row('another-browser', $user), $row('someone-else', $other)]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('sessions.destroy-others'))
        ->assertRedirect();

    expect(DB::table('sessions')->where('id', 'another-browser')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue()
        ->and($user->refresh()->remember_token)->not->toBe('old-token');
});

test('a node admin grant holder gets a grace period and after it must turn two-factor authentication on', function () {
    $grant = NodeAdminGrant::factory()->create();
    $holder = $grant->user->refresh();

    expect($holder->two_factor_grace_until?->isFuture())->toBeTrue();
    $this->actingAs($holder)->get(route('nodes.edit', $grant->node))->assertOk();

    $holder->forceFill(['two_factor_grace_until' => now()->subMinute()])->save();

    $this->actingAs($holder->refresh())->get(route('nodes.edit', $grant->node))->assertRedirect(route('security.edit'));
});

test('remember me is dropped for a platform user however they sign in, a passkey included', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $customer = Membership::factory()->owner()->create()->user;
    $recaller = Auth::guard('web')->getRecallerName();

    // The passkey sign-in calls the guard's login() with the "remember" it read itself.
    Auth::guard('web')->login($admin, remember: true);
    expect(Cookie::hasQueued($recaller))->toBeFalse();

    Auth::guard('web')->login($customer, remember: true);
    expect(Cookie::hasQueued($recaller))->toBeTrue();
});
