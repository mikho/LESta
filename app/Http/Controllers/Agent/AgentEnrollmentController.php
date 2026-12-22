<?php

namespace App\Http\Controllers\Agent;

use App\Contracts\OperationSigner;
use App\Enums\NodeEnrollmentStatus;
use App\Exceptions\OperationSignerUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agent\StoreEnrollmentRequest;
use App\Models\AuditEvent;
use App\Models\Node;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AgentEnrollmentController extends Controller
{
    /**
     * Complete a node's enrollment: exchange a valid, unexpired enrollment token for a
     * long-lived node credential. This is the only unauthenticated agent-facing endpoint,
     * hence its own dedicated "agent-enroll" rate limiter (routes/agent.php).
     *
     * The response also carries the operation signer's public keys, which the node pins: it runs
     * only operations signed with one of them. They are read after the token is checked and before
     * it is spent, so a signer that does not answer fails the enrollment without using the token.
     *
     * The request carries the public key the node's appliers sign results with; only a valid token
     * can set or replace it, and a replacement is audited.
     */
    public function store(StoreEnrollmentRequest $request, OperationSigner $signer): JsonResponse
    {
        $validated = $request->validated();
        $operationKeys = null;

        // The token is checked and spent in one transaction with the node row locked, so two
        // requests carrying the same token can never both receive a credential.
        $outcome = DB::transaction(function () use ($validated, $signer, &$operationKeys): string|JsonResponse {
            $node = Node::query()->where('uuid', $validated['node_uuid'])->lockForUpdate()->first();

            if ($node === null) {
                return response()->json(['error' => 'Node not found.'], 404);
            }

            // Pending: first-time enrollment. Revoked: Node::issueEnrollmentToken() sets exactly
            // this status when a fresh token is issued for an already-Enrolled node (credential
            // rotation -- see IssueNodeEnrollmentToken action's own doc comment), and that fresh
            // token must be able to complete enrollment the same way a first-time one does. Found
            // deploying to a real node: without Revoked here, issuing a rotation token permanently
            // revokes the live credential with no way to ever complete the rotation through this
            // endpoint, even with a valid, unexpired token -- the feature could revoke but never
            // actually rotate.
            $tokenIsValid = in_array($node->enrollment_status, [NodeEnrollmentStatus::Pending, NodeEnrollmentStatus::Revoked], true)
                && $node->enrollment_token_hash !== null
                && $node->enrollment_token_expires_at !== null
                && $node->enrollment_token_expires_at->isFuture()
                && hash_equals($node->enrollment_token_hash, hash('sha256', $validated['enrollment_token']));

            if (! $tokenIsValid) {
                // Deliberately vague: never let a caller distinguish "wrong token" from "expired
                // token" from "wrong node", which would otherwise act as an oracle.
                return response()->json(['error' => 'Invalid or expired enrollment token.'], 422);
            }

            try {
                $operationKeys = $signer->publicKeys();
            } catch (OperationSignerUnavailableException) {
                return response()->json(['error' => 'The operation signer is not reachable; try again once it runs.'], 503);
            }

            $previousResultKey = $node->result_public_key;
            $node->forceFill(['result_public_key' => $validated['result_public_key']]);

            $credential = $node->completeEnrollment($validated['protocol_version'], $validated['agent_version']);

            if ($previousResultKey !== null && $previousResultKey !== $validated['result_public_key']) {
                AuditEvent::record($node, 'node.result_key_replaced', null, null, [
                    'previous' => $previousResultKey,
                    'new' => $validated['result_public_key'],
                ]);
            }

            if (isset($validated['hostname']) && $validated['hostname'] !== $node->hostname) {
                $node->forceFill(['hostname' => $validated['hostname']])->save();
            }

            AuditEvent::record($node, 'node.enrolled', null, null, [
                'protocol_version' => $validated['protocol_version'],
                'agent_version' => $validated['agent_version'],
            ]);

            return $credential;
        });

        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }

        return response()->json([
            'node_credential' => $outcome,
            'heartbeat_interval_seconds' => 60,
            'protocol_version' => '1',
            'operation_keys' => $operationKeys,
        ]);
    }
}
