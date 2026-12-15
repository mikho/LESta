<?php

use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function invitationToken(): string
{
    return str_repeat('a', 64);
}

test('the invited user accepts once and becomes a member', function () {
    $user = User::factory()->create();
    $invitation = AccountInvitation::factory()->withToken(invitationToken())->create(['email' => strtoupper($user->email)]);

    $this->actingAs($user)
        ->get(route('invitations.show', invitationToken()))
        ->assertInertia(fn (Assert $page) => $page->component('auth/invitation')->where('state', 'accept')->where('invitation.account_name', $invitation->account->name));

    $this->actingAs($user)->post(route('invitations.accept', invitationToken()))->assertRedirect(route('dashboard'));

    $membership = Membership::where('user_id', $user->id)->where('account_id', $invitation->account_id)->sole();

    expect($membership->role_id)->toBe($invitation->role_id)
        ->and($invitation->refresh()->accepted_at)->not->toBeNull()
        ->and(AuditEvent::where('action', 'membership.accepted')->where('auditable_id', $membership->id)->exists())->toBeTrue();

    // The link works once.
    $this->actingAs($user)->post(route('invitations.accept', invitationToken()))->assertNotFound();
    $this->actingAs($user)->get(route('invitations.show', invitationToken()))
        ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid')->where('invitation', null));
});

test('another signed-in user cannot accept it', function () {
    $invitation = AccountInvitation::factory()->withToken(invitationToken())->create();
    $other = User::factory()->create();

    $this->actingAs($other)->get(route('invitations.show', invitationToken()))
        ->assertInertia(fn (Assert $page) => $page->where('state', 'wrong_user'));
    $this->actingAs($other)->post(route('invitations.accept', invitationToken()))->assertForbidden();

    expect(Membership::where('account_id', $invitation->account_id)->exists())->toBeFalse();
});

test('a guest whose address has a user is sent to sign in and comes back', function () {
    $user = User::factory()->create();
    AccountInvitation::factory()->withToken(invitationToken())->create(['email' => $user->email]);

    $this->get(route('invitations.show', invitationToken()))
        ->assertInertia(fn (Assert $page) => $page->where('state', 'sign_in'))
        ->assertSessionHas('url.intended', route('invitations.show', invitationToken()));

    $this->post(route('invitations.accept', invitationToken()), ['name' => 'x', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect(route('login'));

    expect($user->memberships()->exists())->toBeFalse();
});

test('a guest whose address has no user sets a password, is signed in and joins', function () {
    $invitation = AccountInvitation::factory()->withToken(invitationToken())->create(['email' => 'new@example.test']);

    $this->get(route('invitations.show', invitationToken()))
        ->assertInertia(fn (Assert $page) => $page->where('state', 'register')->where('invitation.email', 'new@example.test'));

    $this->post(route('invitations.accept', invitationToken()), ['name' => 'New Person', 'password' => 'short', 'password_confirmation' => 'other'])
        ->assertSessionHasErrors('password');
    expect(User::where('email', 'new@example.test')->exists())->toBeFalse();

    $this->post(route('invitations.accept', invitationToken()), ['name' => 'New Person', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
        ->assertRedirect(route('dashboard'));

    $user = User::where('email', 'new@example.test')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->email_verified_at)->not->toBeNull()
        ->and($user->hasAccountRole($invitation->account, 'member'))->toBeTrue();
});

test('an expired, withdrawn or unknown link shows the same page and accepts nothing', function () {
    $user = User::factory()->create();
    AccountInvitation::factory()->withToken(invitationToken())->expired()->create(['email' => $user->email]);

    foreach ([invitationToken(), str_repeat('b', 64)] as $token) {
        $this->actingAs($user)->get(route('invitations.show', $token))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'invalid')->where('invitation', null));
        $this->actingAs($user)->post(route('invitations.accept', $token))->assertNotFound();
    }

    expect($user->memberships()->exists())->toBeFalse();
});
