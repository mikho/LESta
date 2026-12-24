<?php

use App\Actions\Memberships\RemoveMember;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

test('an owner can remove a plain member, with an audit event', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $member = Membership::factory()->for($account)->member()->create();

    app(RemoveMember::class)->handle($owner, $member);

    expect(Membership::find($member->id))->toBeNull()
        ->and(AuditEvent::where('action', 'membership.removed')->where('auditable_id', $member->id)->exists())->toBeTrue();
});

test('removing the only owner of an account is refused, leaving the membership intact', function () {
    $account = Account::factory()->create();
    $onlyOwner = Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(RemoveMember::class)->handle($admin, $onlyOwner);
})->throws(ValidationException::class);

test('removing one of two owners succeeds', function () {
    $account = Account::factory()->create();
    $firstOwner = Membership::factory()->for($account)->owner()->create();
    Membership::factory()->for($account)->owner()->create();
    $admin = Membership::factory()->providerAdmin()->create()->user;

    app(RemoveMember::class)->handle($admin, $firstOwner);

    expect(Membership::find($firstOwner->id))->toBeNull();
});

test('a plain member cannot remove another member', function () {
    $account = Account::factory()->create();
    $member = Membership::factory()->for($account)->member()->create()->user;
    $otherMember = Membership::factory()->for($account)->member()->create();

    app(RemoveMember::class)->handle($member, $otherMember);
})->throws(AuthorizationException::class);

test('a stranger cannot remove a membership', function () {
    $account = Account::factory()->create();
    $membership = Membership::factory()->for($account)->member()->create();
    $stranger = User::factory()->create();

    app(RemoveMember::class)->handle($stranger, $membership);
})->throws(AuthorizationException::class);

test('a platform-scope membership cannot be removed through this action', function () {
    $admin = Membership::factory()->providerAdmin()->create();

    app(RemoveMember::class)->handle($admin->user, $admin);
})->throws(ValidationException::class);

test('removing a member disables the webhooks they created on the account and leaves the others', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $member = Membership::factory()->for($account)->member()->create();
    $theirs = Webhook::factory()->create(['account_id' => $account->id, 'created_by' => $member->user_id]);
    $ownersOwn = Webhook::factory()->create(['account_id' => $account->id, 'created_by' => $owner->id]);

    app(RemoveMember::class)->handle($owner, $member);

    expect($theirs->refresh()->disabled_at)->not->toBeNull()
        ->and($ownersOwn->refresh()->disabled_at)->toBeNull();
});

test('removing an owner withdraws the invitations they sent, so they cannot join again through one (scan F39)', function () {
    $account = Account::factory()->create();
    $alice = Membership::factory()->for($account)->owner()->create()->user;
    $mallory = Membership::factory()->for($account)->owner()->create();
    $planted = AccountInvitation::factory()->for($account)->create(['invited_by' => $mallory->user_id]);
    $alicesInvitation = AccountInvitation::factory()->for($account)->create(['invited_by' => $alice->id]);

    app(RemoveMember::class)->handle($alice, $mallory);

    expect(AccountInvitation::find($planted->id))->toBeNull()
        ->and(AccountInvitation::find($alicesInvitation->id))->not->toBeNull();
});

test('removing a reseller account owner also stops their webhooks and invitations on the managed accounts (scan F39, F54)', function () {
    $resellerAccount = Account::factory()->create();
    $coOwner = Membership::factory()->for($resellerAccount)->owner()->create()->user;
    $removed = Membership::factory()->for($resellerAccount)->owner()->create();
    $managed = Account::factory()->create(['reseller_account_id' => $resellerAccount->id]);
    $ownedDirectly = Account::factory()->create(['reseller_account_id' => $resellerAccount->id]);
    Membership::factory()->for($ownedDirectly)->owner()->create(['user_id' => $removed->user_id]);

    $managedHook = Webhook::factory()->for($managed)->create(['created_by' => $removed->user_id]);
    $keptHook = Webhook::factory()->for($ownedDirectly)->create(['created_by' => $removed->user_id]);
    $managedInvitation = AccountInvitation::factory()->for($managed)->create(['invited_by' => $removed->user_id]);

    app(RemoveMember::class)->handle($coOwner, $removed);

    expect($managedHook->refresh()->disabled_at)->not->toBeNull()
        ->and($keptHook->refresh()->disabled_at)->toBeNull()
        ->and(AccountInvitation::find($managedInvitation->id))->toBeNull();
});
