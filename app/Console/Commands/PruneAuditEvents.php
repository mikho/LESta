<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for the audit log (config/retention.php). Events are removed from the old end only, and
 * the hash of the last one removed is kept as the chain's anchor, so audit:verify-chain still
 * proves that nothing in what remains was changed or taken out.
 */
class PruneAuditEvents extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete audit events past their retention and move the hash chain\'s anchor.';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('retention.audit_events_days'));

        $deleted = DB::transaction(function () use ($cutoff): int {
            // The same lock a new event takes, so no event is written while the anchor moves.
            DB::table('audit_chain_head')->where('id', 1)->lockForUpdate()->first();

            // Ids follow time: everything up to the newest event older than the cutoff goes.
            $last = DB::table('audit_events')->where('created_at', '<', $cutoff)->orderByDesc('id')->first(['id', 'hash']);

            if ($last === null) {
                return 0;
            }

            DB::table('audit_chain_head')->where('id', 1)->update(['anchor_hash' => $last->hash]);

            return DB::table('audit_events')->where('id', '<=', $last->id)->delete();
        });

        $this->info("Deleted {$deleted} audit event(s) older than {$cutoff->toDateString()}.");

        return self::SUCCESS;
    }
}
