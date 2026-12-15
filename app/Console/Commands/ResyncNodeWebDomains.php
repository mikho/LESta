<?php

namespace App\Console\Commands;

use App\Actions\Nodes\ResyncNode;
use App\Enums\NodeEnrollmentStatus;
use App\Models\Node;
use Illuminate\Console\Command;

/**
 * Renders every web domain on every enrolled node (or the --node ones) again from its current
 * desired state. Run it after an upgrade that changes the web server templates, so existing sites
 * get the change too and not only the ones edited later: agent 1.0.102's refusal of tenant links
 * to files they do not own is one.
 */
class ResyncNodeWebDomains extends Command
{
    /**
     * @var string
     */
    protected $signature = 'lesta:nodes:resync-web-domains {--node=* : Only these nodes, by uuid}';

    /**
     * @var string
     */
    protected $description = 'Render every web domain on the enrolled nodes again, after an upgrade that changes the web server templates.';

    /** The agent version whose web server and PHP pool templates this run is meant to apply. */
    private const string TEMPLATE_VERSION = '1.0.103';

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
            if ($node->agent_version === null || version_compare($node->agent_version, self::TEMPLATE_VERSION, '<')) {
                $this->warn("{$node->name}: runs agent ".($node->agent_version ?? 'unknown').', older than '.self::TEMPLATE_VERSION.'. It renders its own, older templates; upgrade it and run this again.');
            }

            $resync->handleWebDomains($node);
            $this->line("{$node->name}: {$node->webDomains()->count()} web domain(s) sent to render again.");
        }

        return self::SUCCESS;
    }
}
