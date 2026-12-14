<?php

namespace App\Http\Controllers\Nodes;

use App\Actions\Nodes\UpgradeNodeAgent;
use App\Http\Controllers\Controller;
use App\Models\Node;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Upgrading a node's agent from the panel to the signed release this control plane carries. The
 * upgrade waits for a passkey confirmation before the operation signer signs it.
 */
class NodeAgentUpgradeController extends Controller
{
    /**
     * The release on offer and whether this node can take it.
     */
    public function show(Request $request, Node $node): JsonResponse
    {
        return response()->json(app(UpgradeNodeAgent::class)->describe($request->user(), $node));
    }

    public function store(Request $request, Node $node): RedirectResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'sha256' => ['required', 'string', 'size:64'],
        ]);

        app(UpgradeNodeAgent::class)->handle($request->user(), $node, $validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Upgrade of the agent on :node recorded. Confirm it with your passkey; the version updates when the node reports back.', ['node' => $node->name])]);

        return back();
    }
}
