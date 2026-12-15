<?php

use App\Actions\Memberships\InviteMember;
use App\Models\Account;
use App\Models\AccountInvitation;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\AccountInvitationNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(fn () => Date::setTestNow(now()->startOfSecond()));

test('an invitation is mailed and makes nobody a member, whether or not the address has a user', function (bool $hasUser) {
    Notification::fake();

    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $hasUser && User::factory()->create(['email' => 'invited@example.test']);
    $usersBefore = User::count();

    $invitation = app(InviteMember::class)->handle($owner, $account, 'Invited Person', 'invited@example.test', 'member');

    expect($invitation->account_id)->toBe($account->id)
        ->and($invitation->role->name)->toBe('member')
        ->and($invitation->expires_at->equalTo(now()->addDays(AccountInvitation::EXPIRE_DAYS)))->toBeTrue()
        ->and(User::count())->toBe($usersBefore)
        ->and(Membership::where('account_id', $account->id)->count())->toBe(1)
        ->and(AuditEvent::where('action', 'membership.invited')->where('auditable_id', $invitation->id)->exists())->toBeTrue();

    Notification::assertSentOnDemand(
        AccountInvitationNotification::class,
        fn ($notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'invited@example.test',
    );
})->with(['an unknown address' => [false], 'an existing user' => [true]]);

test('the answer is the same for a platform administrator and an unconfirmed address', function () {
    Notification::fake();

    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $unconfirmed = User::factory()->unverified()->create();

    app(InviteMember::class)->handle($owner, $account, 'x', $admin->email, 'member');
    app(InviteMember::class)->handle($owner, $account, 'x', $unconfirmed->email, 'member');

    expect(AccountInvitation::where('account_id', $account->id)->count())->toBe(2);
});

test('inviting the same address again replaces the earlier link', function () {
    Notification::fake();

    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;

    $first = app(InviteMember::class)->handle($owner, $account, 'x', 'again@example.test', 'member');
    $second = app(InviteMember::class)->handle($owner, $account, 'x', 'again@example.test', 'owner');

    expect(AccountInvitation::find($first->id))->toBeNull()
        ->and(AccountInvitation::where('email', 'again@example.test')->sole()->id)->toBe($second->id);
});

test('inviting a user who is already a member of the account is rejected', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $existingMember = Membership::factory()->for($account)->member()->create();

    app(InviteMember::class)->handle($owner, $account, 'x', $existingMember->user->email, 'owner');
})->throws(ValidationException::class);

test('an unrecognized role is rejected', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;

    app(InviteMember::class)->handle($owner, $account, 'x', 'x@example.test', 'superadmin');
})->throws(ValidationException::class);

test('a plain member cannot invite anyone', function () {
    $account = Account::factory()->create();
    $member = Membership::factory()->for($account)->member()->create()->user;

    app(InviteMember::class)->handle($member, $account, 'x', 'x@example.test', 'member');
})->throws(AuthorizationException::class);

test('a stranger cannot invite anyone', function () {
    $account = Account::factory()->create();
    $stranger = User::factory()->create();

    app(InviteMember::class)->handle($stranger, $account, 'x', 'x@example.test', 'member');
})->throws(AuthorizationException::class);
