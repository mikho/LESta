<?php

namespace App\Console\Commands;

use App\Actions\Nodes\ResyncNode;
use App\Enums\NodeEnrollmentStatus;
use App\Models\Node;
use Illuminate\Console\Command;

/**
 * Sends every tenant database on every enrolled node (or the --node ones) an update with its
 * current desired state, so the node grants its users again. Run it once after upgrading the
 * nodes to agent 1.0.105 rebuilt on 2026-12-22: older grants also covered databases whose names
 * differed only where the database's own name has an underscore (audit A-32).
 */
class ResyncNodeDatabases extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lesta:nodes:resync-databases {--node=* : Only these nodes, by uuid}';

    /**
     * @var string
     */
    protected $description = 'Grant every tenant database\'s users again on the enrolled nodes, after an upgrade that changes the grants.';

    public function handle(ResyncNode $resync): int
    {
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

        foreach ($nodes as $node) {
            $resync->handleTenantDatabases($node);
            $this->line("{$node->name}: {$node->tenantDatabases()->count()} database(s) sent to grant again.");
        }

        return self::SUCCESS;
    }
}
