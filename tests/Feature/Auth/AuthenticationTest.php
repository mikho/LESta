<?php

use App\Actions\Fortify\UniformSignInTime;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Laravel\Fortify\Features;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('users are rate limited', function () {
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});

test('guesses at one address from many clients meet the hourly limit', function () {
    Sleep::fake();
    $user = User::factory()->create();

    foreach (range(1, 60) as $client) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.'.intdiv($client, 250).'.'.($client % 250)])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

test('one client trying many addresses meets its own limit', function () {
    Sleep::fake();
    foreach (range(1, 20) as $guess) {
        $this->post(route('login.store'), ['email' => "nobody{$guess}@example.com", 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
    }

    $this->post(route('login.store'), ['email' => 'nobody21@example.com', 'password' => 'wrong'])
        ->assertTooManyRequests();
});

test('an address no user has is answered no sooner than a wrong password and is logged', function () {
    Log::spy();
    $started = microtime(true);

    $this->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong'])
        ->assertSessionHasErrors('email');

    expect(microtime(true) - $started)->toBeGreaterThanOrEqual(UniformSignInTime::MINIMUM_MICROSECONDS / 1_000_000);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['ip' => '127.0.0.1'])->once();
});
