<?php

namespace App\Console\Commands;

use App\Actions\Provisioning\RecordsProvisioningOperation;
use App\Contracts\OperationSigner;
use App\Enums\NodeEnrollmentStatus;
use App\Enums\ProvisioningVerb;
use App\Exceptions\OperationSignerUnavailableException;
use App\Models\AuditEvent;
use App\Models\Node;
use App\Models\NodeServiceAction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sends every enrolled node the operation signer's current public keys, staged ones too, as the
 * complete list it pins (node.operation-keys.v1). It is one step of rotating the signing key; the
 * admin guide's "Signed operations" section has the whole runbook. The operation is signed like any
 * other, once an administrator confirms it with a passkey on each node's page, and a node refuses
 * a list that drops the key that signed it.
 */
class PushNodeOperationKeys extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lesta:nodes:push-operation-keys {--node=* : Only these nodes, by uuid}';

    /**
     * @var string
     */
    protected $description = 'Send every enrolled node the operation signer\'s current keys to pin, as one step of a key rotation.';

    public function handle(OperationSigner $signer, RecordsProvisioningOperation $records): int
    {
        try {
            $keys = $this->parseKeys($signer->publicKeys());
        } catch (OperationSignerUnavailableException $exception) {
            $this->error('The operation signer is not reachable: '.$exception->getMessage());

            return self::FAILURE;
        }

        /** @var list<string> $only */
        $only = $this->option('node');

        $nodes = Node::query()
            ->where('enrollment_status', NodeEnrollmentStatus::Enrolled->value)
            ->when($only !== [], fn ($query) => $query->whereIn('uuid', $only))
            ->orderBy('id')
            ->get();

        if ($only !== [] && $nodes->count() !== count(array_unique($only))) {
            $this->error('Not every --node is an enrolled node; nothing was sent.');

            return self::FAILURE;
        }

        $keyIds = array_column($keys, 'key_id');

        foreach ($nodes as $node) {
            DB::transaction(function () use ($node, $keys, $keyIds, $records): void {
                $action = NodeServiceAction::query()->create([
                    'node_id' => $node->id,
                    'user_id' => null,
                    'unit' => NodeServiceAction::OPERATION_KEYS_UNIT,
                    'action' => 'update',
                ]);

                $correlationId = (string) Str::uuid();

                AuditEvent::record($action, 'node.operation_keys_pushed', null, $correlationId, ['key_ids' => $keyIds]);

                $records->record($action, NodeServiceAction::OPERATION_KEYS_CAPABILITY, ProvisioningVerb::Update, ['keys' => $keys], $correlationId);
            });

            $this->line("{$node->name} ({$node->uuid}): keys ".implode(', ', $keyIds).' sent');
        }

        $this->info("Sent to {$nodes->count()} node(s). Each node's operations show when it pinned them.");
        $this->line('The signer signs a key change only with a passkey\'s confirmation: confirm it on each node\'s page.');

        return self::SUCCESS;
    }

    /**
     * @return list<array{key_id: int, public_key: string}>
     */
    private function parseKeys(string $pinned): array
    {
        $keys = [];

        foreach (explode(',', $pinned) as $entry) {
            [$id, $publicKey] = explode(':', $entry, 2) + [1 => ''];

            $keys[] = ['key_id' => (int) $id, 'public_key' => $publicKey];
        }

        return $keys;
    }
}
