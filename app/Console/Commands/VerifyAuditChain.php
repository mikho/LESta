<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs daily (routes/console.php) and logs the verified head as a checkpoint outside the database.
 * Walks audit_events in insertion order, recomputing each row's own hash from its real stored
 * fields plus the previous row's real stored hash (the exact same formula AuditEvent's own
 * creating() hook already used when the row was first written -- see that hook's own doc comment
 * for why created_at is deliberately excluded), and reports the first row where either the
 * recomputed hash does not match what's stored, or previous_hash does not match the prior row's
 * own stored hash. Either mismatch means that row (or one before it) was altered, or a row was
 * deleted outright, after it was first written -- this table has no application route or policy
 * exposing edit/delete, so a real mismatch here means something reached the database directly.
 */
class VerifyAuditChain extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'audit:verify-chain';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify the audit_events hash chain has not been tampered with.';

    public function handle(): int
    {
        // The chain starts at the hash of the last event retention removed (null if none was).
        $head = DB::table('audit_chain_head')->where('id', 1)->first();
        ['broken_at' => $brokenAt, 'checked' => $checked, 'last_hash' => $previousHash, 'keyed' => $keyed] = AuditEvent::walkChain($head?->anchor_hash);

        if ($brokenAt !== null) {
            $this->error("Audit chain broken at audit_events.id={$brokenAt} (checked {$checked} row(s) before stopping). This row, or one before it, was altered or removed after it was first written.");

            return self::FAILURE;
        }

        // The newest event must be the one the head names, or the end of the log was cut off.
        if ($head === null || $head->hash !== $previousHash) {
            $this->error("Audit chain head does not match the newest event (checked {$checked} row(s)). Events were removed from the end of the log, or the head row was changed.");

            return self::FAILURE;
        }

        // Removing the oldest events and setting the anchor by hand looks like a prune, except that
        // audit:prune names the anchor in a keyed event. Events written before the key cannot tell.
        if ($head?->anchor_hash !== null && AuditEvent::query()->orderBy('id')->value('chain_version') === AuditEvent::KEYED_CHAIN) {
            $named = AuditEvent::query()
                ->where('action', AuditEvent::PRUNED_ACTION)
                ->where('auditable_type', AuditEvent::CHAIN_AUDITABLE)
                ->orderByDesc('id')
                ->first()?->metadata['anchor_hash'] ?? null;

            if ($named !== $head->anchor_hash) {
                $this->error('The chain anchor is not the one the last audit:prune recorded. The oldest events were removed outside the panel.');

                return self::FAILURE;
            }
        }

        // A checkpoint outside the database: the log keeps every day's head, so cutting the log
        // back and rewriting it shows against an earlier day's head even with the key.
        Log::info('Audit chain verified.', ['events' => $checked, 'head' => $previousHash, 'keyed' => $keyed]);

        if (! $keyed && $checked > 0) {
            $this->warn('No event is keyed yet (written before the 2026-12-22 upgrade); the next one will be.');
        }

        $this->info("Audit chain verified intact across {$checked} row(s).");

        return self::SUCCESS;
    }
}
