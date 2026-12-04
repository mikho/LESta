<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Provisioning\ManagesSignerPasskeys;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Passkeys\Passkey;

/**
 * Adding one of the user's passkeys to the operation signer's list, or removing it, confirmed
 * with a passkey already on it.
 */
class SignerPasskeyController extends Controller
{
    /**
     * @param  'add'|'remove'  $change
     */
    public function options(Request $request, Passkey $passkey, string $change): JsonResponse
    {
        return response()->json(['options' => app(ManagesSignerPasskeys::class)->options($request->user(), $passkey, $change)]);
    }

    /**
     * @param  'add'|'remove'  $change
     */
    public function store(Request $request, Passkey $passkey, string $change): JsonResponse
    {
        app(ManagesSignerPasskeys::class)->apply($request->user(), $passkey, $change, $request->input('credential'));

        Inertia::flash('toast', ['type' => 'success', 'message' => $change === 'add'
            ? __('The operation signer accepts this passkey now.')
            : __('The operation signer no longer accepts this passkey.')]);

        return response()->json(['redirect' => route('security.edit')]);
    }
}
