<?php

namespace App\Http\Controllers\Nodes;

use App\Actions\Provisioning\ConfirmsOperationWithPasskey;
use App\Http\Controllers\Controller;
use App\Models\ProvisioningOperation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The passkey confirmation of an operation the signer signs only that way: the WebAuthn options,
 * then the assertion, in the shape @laravel/passkeys' verify() sends and reads.
 */
class OperationConfirmationController extends Controller
{
    public function options(Request $request, ProvisioningOperation $operation): JsonResponse
    {
        return response()->json(['options' => app(ConfirmsOperationWithPasskey::class)->options($request->user(), $operation)]);
    }

    public function store(Request $request, ProvisioningOperation $operation): JsonResponse
    {
        $node = app(ConfirmsOperationWithPasskey::class)->confirm($request->user(), $operation, $request->input('credential'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Confirmed. The node runs it at its next heartbeat.')]);

        return response()->json(['redirect' => route('nodes.edit', $node)]);
    }
}
