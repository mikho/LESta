<?php

namespace App\Http\Controllers\Agent;

use App\Actions\Provisioning\CompletesProvisioningOperation;
use App\Actions\Provisioning\VerifiesSignedResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\StoreOperationResultsRequest;
use App\Models\Node;
use Illuminate\Http\JsonResponse;

class AgentOperationResultController extends Controller
{
    /**
     * Ingest a batch of results a node's appliers signed. Each is verified on its own
     * (VerifiesSignedResult) before it changes anything; one that fails is dropped and audited, never
     * failing the batch, and is still acknowledged so the node does not send it again. Resending the
     * same batch is safe: the second attempt finds the operation already answered.
     */
    public function store(StoreOperationResultsRequest $request, VerifiesSignedResult $verifies, CompletesProvisioningOperation $completes): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('node');

        $accepted = 0;

        foreach ($request->validated('results') as $entry) {
            $verified = $verifies->handle($node, $entry);

            if ($verified !== null && $completes->handle($verified['operation'], $verified['result'])) {
                $accepted++;
            }
        }

        return response()->json(['accepted' => $accepted]);
    }
}
