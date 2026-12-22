<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database cache store removes an expired row only when the same key is read again. Rate
 * limiter counters keyed by a client address or a guessed name are never read again, so their
 * rows stayed for good. This deletes expired rows from the store's cache and lock tables.
 */
class PruneExpiredCacheEntries extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cache:prune-expired';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete expired rows from the database cache store.';

    public function handle(): int
    {
        /** @var array{connection?: string|null, table?: string, lock_connection?: string|null, lock_table?: string|null} $store */
        $store = config('cache.stores.database', []);

        $deleted = $this->prune($store['connection'] ?? null, $store['table'] ?? 'cache')
            + $this->prune($store['lock_connection'] ?? $store['connection'] ?? null, $store['lock_table'] ?? 'cache_locks');

        $this->info("Deleted {$deleted} expired cache row(s).");

        return self::SUCCESS;
    }

    private function prune(?string $connection, string $table): int
    {
        if (! Schema::connection($connection)->hasTable($table)) {
            return 0;
        }

        return DB::connection($connection)->table($table)->where('expiration', '<=', now()->getTimestamp())->delete();
    }
}
