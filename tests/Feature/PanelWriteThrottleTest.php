<?php

use App\Models\Account;
use App\Models\Membership;
use Illuminate\Support\Facades\RateLimiter;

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
