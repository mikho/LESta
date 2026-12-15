<?php

use App\Actions\Users\ExportUserData;
use App\Enums\RoleScope;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SecurityAlertNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/**
 * The actions recorded about a user, oldest first.
 *
 * @return list<string>
 */
function securityActions(User $user): array
{
    return AuditEvent::query()->where('auditable_type', $user->getMorphClass())->where('auditable_id', $user->id)->orderBy('id')->pluck('action')->all();
}

function assertAlertMailedTo(string $address): void
{
    Notification::assertSentOnDemand(SecurityAlertNotification::class, fn ($notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === $address);
}

test('signing in, a wrong password and signing out are recorded', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->post(route('logout'));

    expect(securityActions($user))->toBe(['auth.login_failed', 'auth.login', 'auth.logout']);
});

test('a wrong password for an address nobody has writes nothing', function () {
    $this->post(route('login.store'), ['email' => 'nobody@example.com', 'password' => 'wrong-password']);

    expect(AuditEvent::query()->count())->toBe(0);
});

test('a password change is recorded and mailed to the user', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors();

    expect(securityActions($user))->toContain('auth.password_changed');
    assertAlertMailedTo($user->email);
});

test('a reset and second-factor changes are recorded and mailed', function (Closure $event, string $action) {
    Notification::fake();
    $user = User::factory()->create();

    event($event($user));

    expect(securityActions($user))->toBe([$action]);
    assertAlertMailedTo($user->email);
})->with([
    'password reset' => [fn (User $user) => new PasswordReset($user), 'auth.password_reset'],
    'two-factor on' => [fn (User $user) => new TwoFactorAuthenticationConfirmed($user), 'auth.two_factor_enabled'],
    'two-factor off' => [fn (User $user) => new TwoFactorAuthenticationDisabled($user), 'auth.two_factor_disabled'],
]);

test('a changed address is recorded with both addresses and mailed to the old one', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'old@example.com', 'pending_email' => 'new@example.com']);

    $this->actingAs($user)
        ->get(URL::temporarySignedRoute('profile.email.confirm', now()->addHour(), ['user' => $user->id, 'hash' => sha1('new@example.com')]))
        ->assertRedirect(route('profile.edit'));

    expect(AuditEvent::query()->where('action', 'user.email_changed')->sole()->metadata)->toBe(['from' => 'old@example.com', 'to' => 'new@example.com']);
    assertAlertMailedTo('old@example.com');
});

test('a mail server that is down does not block the change', function () {
    Notification::shouldReceive('route')->andThrow(new RuntimeException('smtp down'));
    $user = User::factory()->create();

    event(new TwoFactorAuthenticationConfirmed($user));

    expect(securityActions($user))->toBe(['auth.two_factor_enabled']);
});

test('the data export is recorded and holds sessions and the events about the user', function () {
    $user = User::factory()->create();
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $user->id, 'ip_address' => '203.0.113.9', 'user_agent' => 'TestBrowser/1.0', 'payload' => '', 'last_activity' => now()->timestamp]);
    AuditEvent::record($user, 'user.email_changed', User::factory()->create(), null, ['from' => 'a@example.com', 'to' => 'b@example.com']);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('profile.export'))->assertOk();

    $export = app(ExportUserData::class)->handle($user);

    expect($export['sessions'][0]['ip_address'])->toBe('203.0.113.9')
        ->and(array_column($export['audit_events_about_you'], 'action'))->toBe(['user.email_changed', 'user.data_exported'])
        ->and($export['audit_events_about_you'][0]['detail'])->toBe(['from' => 'a@example.com', 'to' => 'b@example.com'])
        ->and(array_column($export['audit_events_as_actor'], 'action'))->toBe(['user.data_exported']);
});

test('a role change records what was added and removed', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $role = Role::factory()->create(['name' => 'helpdesk', 'scope' => RoleScope::Platform]);
    $kept = Permission::query()->firstOrCreate(['name' => 'accounts.update']);
    $dropped = Permission::query()->firstOrCreate(['name' => 'accounts.delete']);
    $added = Permission::query()->firstOrCreate(['name' => 'packages.view']);
    $role->permissions()->sync([$kept->id, $dropped->id]);

    $this->actingAs($admin)->put(route('roles.update', $role), ['name' => 'support', 'permissions' => [$kept->name, $added->name]])->assertSessionHasNoErrors();

    expect(AuditEvent::query()->where('action', 'role.updated')->sole()->metadata)->toBe([
        'name' => ['from' => 'helpdesk', 'to' => 'support'],
        'permissions_added' => ['packages.view'],
        'permissions_removed' => ['accounts.delete'],
    ]);
});
