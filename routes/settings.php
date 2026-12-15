<?php

use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SignerPasskeyController;
use App\Http\Controllers\Settings\WebhookController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // An address change mails a link to an address the user types: six a minute is plenty.
    Route::patch('settings/profile', [ProfileController::class, 'update'])->middleware('throttle:6,1')->name('profile.update');
    Route::get('settings/profile/email/{user}/{hash}', [ProfileController::class, 'confirmEmail'])
        ->whereNumber('user')
        ->middleware(['signed', 'throttle:6,1'])
        ->name('profile.email.confirm');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The export holds the same personal data the profile page shows, so it asks for the password again.
    Route::get('settings/profile/export', [ProfileController::class, 'export'])
        ->middleware(RequirePassword::class)
        ->name('profile.export');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::get('settings/signer-passkeys/{passkey}/{change}/options', [SignerPasskeyController::class, 'options'])
        ->whereIn('change', ['add', 'remove'])
        ->middleware('throttle:20,1')
        ->name('signer-passkeys.options');
    Route::post('settings/signer-passkeys/{passkey}/{change}', [SignerPasskeyController::class, 'store'])
        ->whereIn('change', ['add', 'remove'])
        ->middleware('throttle:20,1')
        ->name('signer-passkeys.store');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::delete('settings/sessions', [SecurityController::class, 'destroyOtherSessions'])
        ->middleware([RequirePassword::class, 'throttle:6,1'])
        ->name('sessions.destroy-others');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');

    // Creating a token asks for the password again, like the security page.
    Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])
        ->middleware(RequirePassword::class)
        ->name('api-tokens.index');
    Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])
        ->middleware([RequirePassword::class, 'throttle:10,1'])
        ->name('api-tokens.store');
    Route::delete('settings/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

    // Adding a webhook shows its signing secret once, so it asks for the password again too.
    Route::get('settings/webhooks', [WebhookController::class, 'index'])
        ->middleware(RequirePassword::class)
        ->name('webhooks.index');
    Route::post('settings/webhooks', [WebhookController::class, 'store'])
        ->middleware([RequirePassword::class, 'throttle:10,1'])
        ->name('webhooks.store');
    Route::post('settings/webhooks/{webhook}/test', [WebhookController::class, 'test'])->middleware('throttle:10,1')->name('webhooks.test');
    Route::delete('settings/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('webhooks.destroy');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
