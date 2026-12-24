<?php

use App\Enums\SuspensionSource;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\Membership;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

test('an owner can invite, withdraw the invitation and remove a member through the real routes', function () {
    Notification::fake();
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $membership = Membership::factory()->for($account)->member()->create();

    $this->actingAs($owner)
        ->post(route('accounts.memberships.store', $account), [
            'name' => 'New Member',
            'email' => 'new-member@example.test',
            'role' => 'member',
        ])
        ->assertRedirect(route('accounts.show', $account));

    $invitation = AccountInvitation::where('email', 'new-member@example.test')->sole();

    $this->actingAs($owner)
        ->get(route('accounts.show', $account))
        ->assertInertia(fn (Assert $page) => $page->where('invitations.0.email', 'new-member@example.test')->missing('invitations.0.token_hash'));

    $this->actingAs($owner)
        ->delete(route('accounts.invitations.destroy', [$account, $invitation]))
        ->assertRedirect(route('accounts.show', $account));
    $this->actingAs($owner)
        ->delete(route('accounts.memberships.destroy', [$account, $membership]))
        ->assertRedirect(route('accounts.show', $account));

    expect(AccountInvitation::find($invitation->id))->toBeNull()
        ->and(Membership::find($membership->id))->toBeNull();
});

test('a member can leave an account, and only the invitation\'s own account can withdraw it', function () {
    $account = Account::factory()->create();
    Membership::factory()->for($account)->owner()->create();
    $membership = Membership::factory()->for($account)->member()->create();
    $otherOwner = Membership::factory()->owner()->create();
    $invitation = AccountInvitation::factory()->for($account)->create();

    $this->actingAs($otherOwner->user)
        ->delete(route('accounts.invitations.destroy', [$otherOwner->account, $invitation]))
        ->assertNotFound();
    $this->actingAs($membership->user)
        ->delete(route('accounts.invitations.destroy', [$account, $invitation]))
        ->assertForbidden();

    $this->actingAs($membership->user)
        ->delete(route('accounts.memberships.destroy', [$account, $membership]))
        ->assertRedirect(route('dashboard'));

    expect(Membership::find($membership->id))->toBeNull()
        ->and(AccountInvitation::find($invitation->id))->not->toBeNull();
});

test('a member is removed only through their own account, so a suspended account is not reached through another (scan F56)', function () {
    $suspended = Account::factory()->create();
    $owner = Membership::factory()->for($suspended)->owner()->create()->user;
    $member = Membership::factory()->for($suspended)->member()->create();
    $other = Account::factory()->create();
    Membership::factory()->for($other)->owner()->create(['user_id' => $owner->id]);
    $suspended->suspend(SuspensionSource::Provider);

    $this->actingAs($owner)
        ->delete(route('accounts.memberships.destroy', [$other, $member]))
        ->assertNotFound();
    $this->actingAs($owner)
        ->delete(route('accounts.memberships.destroy', [$suspended, $member]))
        ->assertForbidden();

    expect(Membership::find($member->id))->not->toBeNull();
});

test('a plain member gets a 403 attempting to invite or remove a member', function () {
    $account = Account::factory()->create();
    $member = Membership::factory()->for($account)->member()->create()->user;
    $otherMember = Membership::factory()->for($account)->member()->create();

    $this->actingAs($member)
        ->post(route('accounts.memberships.store', $account), ['name' => 'x', 'email' => 'x@example.test', 'role' => 'member'])
        ->assertForbidden();

    $this->actingAs($member)
        ->delete(route('accounts.memberships.destroy', [$account, $otherMember]))
        ->assertForbidden();
});

test('the account show page exposes canInviteMembers/canRemoveMembers correctly for an owner versus a member', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $member = Membership::factory()->for($account)->member()->create()->user;

    $this->actingAs($owner)
        ->get(route('accounts.show', $account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canInviteMembers', true)
            ->where('canRemoveMembers', true)
        );

    $this->actingAs($member)
        ->get(route('accounts.show', $account))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canInviteMembers', false)
            ->where('canRemoveMembers', false)
        );
});

test('inviting a duplicate member surfaces a validation error, not a 500', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $existingMember = Membership::factory()->for($account)->member()->create();

    $this->actingAs($owner)
        ->post(route('accounts.memberships.store', $account), [
            'name' => 'x',
            'email' => $existingMember->user->email,
            'role' => 'owner',
        ])
        ->assertSessionHasErrors('email');
});

test('removing the last owner surfaces a validation error, not a 500', function () {
    $account = Account::factory()->create();
    $onlyOwner = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $this->actingAs($admin)
        ->delete(route('accounts.memberships.destroy', [$account, $onlyOwner]))
        ->assertSessionHasErrors('membership');

    expect(Membership::find($onlyOwner->id))->not->toBeNull();
});
