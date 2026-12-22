<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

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

        try {
            $deleted = DB::transaction(function () use ($cutoff): int {
                // The same lock a new event takes, so no event is written while the anchor moves.
                DB::table('audit_chain_head')->where('id', 1)->lockForUpdate()->first();

                // Ids follow time: everything up to the newest event older than the cutoff goes.
                $last = DB::table('audit_events')->where('created_at', '<', $cutoff)->orderByDesc('id')->first(['id', 'hash']);

                if ($last === null) {
                    return 0;
                }

                // Only events that verify are removed: one dated back to fall past the cutoff no longer
                // matches its keyed hash, so the prune stops instead of erasing it (audit A-20).
                $anchor = DB::table('audit_chain_head')->where('id', 1)->value('anchor_hash');
                $brokenAt = AuditEvent::walkChain($anchor, $last->id)['broken_at'];

                if ($brokenAt !== null) {
                    throw new RuntimeException("Audit chain broken at audit_events.id={$brokenAt}; nothing was pruned. Run audit:verify-chain.");
                }

                DB::table('audit_chain_head')->where('id', 1)->update(['anchor_hash' => $last->hash]);

                $deleted = DB::table('audit_events')->where('id', '<=', $last->id)->delete();

                // A keyed event names the new anchor, so moving the anchor by hand after deleting the
                // oldest events shows in audit:verify-chain.
                AuditEvent::query()->create([
                    'auditable_type' => AuditEvent::CHAIN_AUDITABLE,
                    'auditable_id' => 1,
                    'action' => AuditEvent::PRUNED_ACTION,
                    'correlation_id' => (string) Str::uuid(),
                    'metadata' => ['anchor_hash' => $last->hash, 'deleted' => $deleted],
                ]);

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            Log::critical($exception->getMessage());
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} audit event(s) older than {$cutoff->toDateString()}.");

        return self::SUCCESS;
    }
}
