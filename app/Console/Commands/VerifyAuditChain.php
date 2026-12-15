<?php

namespace App\Console\Commands;

use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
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
        $previousHash = $head?->anchor_hash;
        $checked = 0;
        $brokenAt = null;

        AuditEvent::query()->orderBy('id')->chunkById(500, function ($events) use (&$previousHash, &$checked, &$brokenAt): bool {
            foreach ($events as $event) {
                $checked++;

                $expectedHash = $event->chainHash($previousHash);

                if ($event->previous_hash !== $previousHash || $event->hash !== $expectedHash) {
                    $brokenAt = $event->id;

                    return false;
                }

                $previousHash = $event->hash;
            }

            return true;
        });

        if ($brokenAt !== null) {
            $this->error("Audit chain broken at audit_events.id={$brokenAt} (checked {$checked} row(s) before stopping). This row, or one before it, was altered or removed after it was first written.");

            return self::FAILURE;
        }

        // The newest event must be the one the head names, or the end of the log was cut off.
        if ($head === null || $head->hash !== $previousHash) {
            $this->error("Audit chain head does not match the newest event (checked {$checked} row(s)). Events were removed from the end of the log, or the head row was changed.");

            return self::FAILURE;
        }

        $this->info("Audit chain verified intact across {$checked} row(s).");

        return self::SUCCESS;
    }
}
