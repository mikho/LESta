<?php

use App\Contracts\OperationSigner;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Support\Base64Url;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function () {
    Notification::fake();
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'current_password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    // The old address stays until the link mailed to the new one is opened.
    expect($user->name)->toBe('Test User');
    expect($user->email)->not->toBe('test@example.com');
    expect($user->pending_email)->toBe('test@example.com');
    expect($user->email_verified_at)->not->toBeNull();
    Notification::assertSentOnDemand(
        ConfirmEmailChangeNotification::class,
        fn ($notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'test@example.com',
    );
});

test('the new address is taken only by its signed link, opened by the same user', function () {
    $user = User::factory()->create(['pending_email' => 'new@example.com']);
    $link = fn (User $for, string $email): string => URL::temporarySignedRoute('profile.email.confirm', now()->addHour(), ['user' => $for->id, 'hash' => sha1($email)]);

    $this->actingAs($user)->get(route('profile.email.confirm', ['user' => $user->id, 'hash' => sha1('new@example.com')]))->assertForbidden();
    $this->actingAs($user)->get($link($user, 'other@example.com'))->assertForbidden();
    $this->actingAs(User::factory()->create())->get($link($user, 'new@example.com'))->assertForbidden();
    expect($user->refresh()->pending_email)->toBe('new@example.com');

    $this->actingAs($user)->get($link($user, 'new@example.com'))->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email)->toBe('new@example.com')
        ->and($user->pending_email)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull();
});

test('an address someone else took in the meantime is not taken over', function () {
    $user = User::factory()->create(['pending_email' => 'taken@example.com']);
    User::factory()->create(['email' => 'taken@example.com']);
    $email = $user->email;

    $this->actingAs($user)
        ->get(URL::temporarySignedRoute('profile.email.confirm', now()->addHour(), ['user' => $user->id, 'hash' => sha1('taken@example.com')]))
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email)->toBe($email)->and($user->pending_email)->toBeNull();
});

test('asking for an address another login has is answered as for any other address (scan F67)', function () {
    Notification::fake();
    User::factory()->create(['email' => 'taken@example.com']);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'taken@example.com'])
        ->assertSessionHasErrors('current_password')
        ->assertSessionDoesntHaveErrors('email');

    $this->actingAs($user)
        ->patch(route('profile.update'), ['name' => 'Test User', 'email' => 'taken@example.com', 'current_password' => 'password'])
        ->assertSessionHasNoErrors();

    expect($user->refresh()->email)->not->toBe('taken@example.com')
        ->and($user->pending_email)->toBe('taken@example.com');
});

test('a name with Markdown in it is not a link or an image in the mail (scan F72)', function () {
    $user = User::factory()->create([
        'name' => '[Verify your billing](https://evil.example/login) ![](https://evil.example/t.png)',
        'pending_email' => 'victim@example.com',
    ]);

    $html = (string) (new ConfirmEmailChangeNotification($user))->toMail(new AnonymousNotifiable)->render();

    expect($html)->not->toContain('href="https://evil.example')
        ->and($html)->not->toContain('src="https://evil.example')
        ->and($html)->toContain('Verify your billing');
});

test('a new email address needs the current password', function (?string $password) {
    $user = User::factory()->create();
    $email = $user->email;

    $this->actingAs($user)
        ->patch(route('profile.update'), array_filter(['name' => 'Test User', 'email' => 'someone-else@example.com', 'current_password' => $password]))
        ->assertSessionHasErrors('current_password');

    expect($user->refresh()->email)->toBe($email);
})->with([null, 'wrong-password']);

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh())->not->toBeNull();
});

test('the only owner of an account cannot delete their login', function () {
    $membership = Membership::factory()->owner()->create();
    $owner = $membership->user;

    $this->actingAs($owner)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('deletion');

    expect($owner->fresh())->not->toBeNull();
});

test('a login whose passkey the operation signer still accepts cannot be deleted (scan F36)', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => Base64Url::encode(random_bytes(16)),
        'credential' => ['credentialPublicKey' => Base64Url::encode('key')],
    ]);
    $signer = app(OperationSigner::class);
    $signer->listPasskey($passkey->credential_id);

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('deletion');
    expect($user->fresh())->not->toBeNull();

    $signer->unavailable = true;
    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('deletion');

    $signer->unavailable = false;
    $signer->passkeys = [];
    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors();
    expect($user->fresh())->toBeNull();
});

test('an owner can delete their login when the account has another owner', function () {
    $membership = Membership::factory()->owner()->create();
    Membership::factory()->owner()->create(['account_id' => $membership->account_id]);

    $this->actingAs($membership->user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect($membership->user->fresh())->toBeNull();
    $this->assertDatabaseHas('audit_events', ['action' => 'user.deleted', 'actor_id' => $membership->user_id]);
});

test('the export holds the users own data and no secrets', function () {
    $user = User::factory()->create(['name' => 'Ada Export']);

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('profile.export'))
        ->assertOk()
        ->assertDownload();

    $body = $response->streamedContent();

    expect($body)->toContain('Ada Export')->toContain($user->email)
        ->not->toContain($user->password);
});
