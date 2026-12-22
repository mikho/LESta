<?php

use App\Models\Account;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * Uses up the user's writes for this minute, as 240 requests would.
 */
function spendPanelWrites(int $userId): void
{
    $key = md5('panel-writes'.'panel-writes:'.$userId);

    foreach (range(1, 240) as $ignored) {
        RateLimiter::hit($key, 60);
    }
}

test('a user over the write limit is refused changes and still reads', function () {
    $owner = Membership::factory()->for(Account::factory())->owner()->create()->user;

    $this->actingAs($owner)->post(route('domains.store'), [])->assertSessionHasErrors();

    spendPanelWrites($owner->id);

    $this->actingAs($owner)->post(route('domains.store'), [])->assertTooManyRequests();
    $this->actingAs($owner)->get(route('dashboard'))->assertOk();
});

test('the write limit is counted a user at a time', function () {
    $owner = Membership::factory()->for(Account::factory())->owner()->create()->user;
    $other = Membership::factory()->for(Account::factory())->owner()->create()->user;

    spendPanelWrites($owner->id);

    $this->actingAs($other)->post(route('domains.store'), [])->assertSessionHasErrors();
});

test('a route with its own throttle is not counted against the write limit', function () {
    $owner = Membership::factory()->for(Account::factory())->owner()->create()->user;

    spendPanelWrites($owner->id);

    $this->actingAs($owner)->patch(route('profile.update'), [])->assertSessionHasErrors();
});

test('every route throttle of its own is counted apart from the others', function () {
    $unprefixed = collect(Route::getRoutes()->getRoutes())
        ->flatMap(fn ($route) => collect($route->gatherMiddleware())->filter(fn ($middleware) => is_string($middleware) && preg_match('/^throttle:\d+,\d+\z/', $middleware) === 1)->map(fn () => $route->uri()))
        ->values()
        ->all();

    expect($unprefixed)->toBe([]);
});

test('many changes on one throttled route leave another throttled route open', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $ignored) {
        $this->actingAs($user)->patch(route('profile.update'), [])->assertSessionHasErrors();
    }

    $this->actingAs($user)->patch(route('profile.update'), [])->assertTooManyRequests();
    $this->actingAs($user)->put(route('user-password.update'), [])->assertSessionHasErrors();
});

test('deleting the login allows six password guesses a minute', function () {
    $user = User::factory()->create();

    foreach (range(1, 6) as $ignored) {
        $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'wrong'])->assertSessionHasErrors('password');
    }

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'wrong'])->assertTooManyRequests();
    expect($user->fresh())->not->toBeNull();
});
