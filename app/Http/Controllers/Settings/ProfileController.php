<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Users\ExportUserData;
use App\Actions\Users\ListUserDeletionBlockers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AuditEvent;
use App\Models\User;
use App\Notifications\ConfirmEmailChangeNotification;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $email = (string) $request->validated('email');

        $user->name = $request->validated('name');

        // A new address is the user's only once they open the link mailed to it. Until then the
        // old one stays, so nobody can park their login on an address that is someone else's.
        if ($email !== $user->email) {
            $user->pending_email = $email;
            $user->save();

            Notification::route('mail', $email)->notify(new ConfirmEmailChangeNotification($user));

            SecurityLog::record($user, 'user.email_change_requested', ['to' => $email]);

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated. Open the link we sent to :email to start using that address.', ['email' => $email])]);

            return to_route('profile.edit');
        }

        $user->pending_email = null;
        $user->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Take the address the signed link was mailed to as the user's own.
     */
    public function confirmEmail(Request $request, int $user, string $hash): RedirectResponse
    {
        $current = $request->user();
        $pending = $current->pending_email;

        abort_unless($current->id === $user && $pending !== null && hash_equals(sha1($pending), $hash), 403);

        if (User::query()->where('email', $pending)->whereKeyNot($current->id)->exists()) {
            $current->forceFill(['pending_email' => null])->save();

            Inertia::flash('toast', ['type' => 'error', 'message' => __('That address is in use by another login.')]);

            return to_route('profile.edit');
        }

        $previous = $current->email;

        $current->forceFill(['email' => $pending, 'pending_email' => null, 'email_verified_at' => now()])->save();

        // The mail goes to the address that was replaced: its owner is the one who must know.
        SecurityLog::record($current, 'user.email_changed', ['from' => $previous, 'to' => $pending], __('The email address of your login was changed to :email.', ['email' => $pending]), $previous);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your email address is now :email.', ['email' => $pending])]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, ListUserDeletionBlockers $blockers): RedirectResponse
    {
        $user = $request->user();

        $reasons = $blockers->handle($user);

        if ($reasons !== []) {
            return back()->withErrors(['deletion' => implode(' ', $reasons)]);
        }

        AuditEvent::record($user, 'user.deleted', $user);

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Download everything the panel holds about the signed-in user as JSON.
     */
    public function export(Request $request, ExportUserData $export): StreamedResponse
    {
        $data = $export->handle($request->user());

        SecurityLog::record($request->user(), 'user.data_exported');

        return response()->streamDownload(
            fn () => print json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'my-data-'.now()->format('Ymd').'.json',
            ['Content-Type' => 'application/json'],
        );
    }
}
