<?php

namespace App\Actions\AccountBackups;

use App\Models\AccountBackupDownload;
use App\Models\AccountBackupImport;
use App\Models\Backup;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Whether the control plane's disk has room to hold a backup file for a while: an uploaded backup
 * waiting for its node, or a prepared download. Both are kept under storage/ and are as large as
 * 4 GB, and any account owner can start one, so a start is refused when the disk could not take it
 * with a margin to spare. Space the uploads and downloads already started will still write is
 * counted as taken, and starts run one at a time (exclusively()), so two starts cannot both be
 * given the same free space (scan F45, F69).
 */
class ChecksStagingSpace
{
    /** Space that must remain free after the file, so the panel's own logs and sessions keep working. */
    private const int MARGIN_BYTES = 2 * 1024 * 1024 * 1024;

    /** Space that must remain free after a chunk an upload already started writes. */
    private const int WRITE_MARGIN_BYTES = 1024 * 1024 * 1024;

    private const string LOCK = 'backup-staging-space';

    /**
     * Runs $start, which checks for room and records the upload or download, while no other start
     * runs.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $start
     * @return TResult
     *
     * @throws ValidationException when another start holds the lock for too long
     */
    public function exclusively(Closure $start): mixed
    {
        try {
            return Cache::lock(self::LOCK, 30)->block(10, $start);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['backup' => __('The server is busy. Try again in a moment.')]);
        }
    }

    /**
     * Whether a new upload or download of up to $bytes fits next to what the ones already started
     * will still write. Refused when the free space cannot be read.
     */
    public function hasRoomFor(int $bytes): bool
    {
        $free = $this->freeBytes();

        return $free !== false && $free - $this->reservedBytes() >= $bytes + self::MARGIN_BYTES;
    }

    /**
     * Whether a chunk of an upload already started can still be written.
     */
    public function hasRoomToWrite(int $bytes): bool
    {
        $free = $this->freeBytes();

        return $free !== false && $free >= $bytes + self::WRITE_MARGIN_BYTES;
    }

    /**
     * What the uploads and downloads started and not yet expired may still write: an upload up to
     * the import limit, a download twice its backup's size, less what each has written.
     */
    public function reservedBytes(): int
    {
        $uploads = AccountBackupImport::query()
            ->where('status', 'uploading')
            ->where('expires_at', '>', now())
            ->pluck('size_bytes')
            ->sum(fn (int $written): int => max(0, AccountBackupImport::MAX_BYTES - $written));

        $accountDownloads = AccountBackupDownload::query()
            ->with('backup:id,size_bytes')
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->get(['id', 'account_backup_id', 'size_bytes'])
            ->sum(fn (AccountBackupDownload $download): int => max(0, (int) ($download->backup->size_bytes ?? 0) * 2 - $download->size_bytes));

        $nodeDownloads = Backup::query()
            ->whereNotNull('download_token_hash')
            ->whereNull('download_ready_at')
            ->where('download_expires_at', '>', now())
            ->pluck('size_bytes')
            ->sum(fn (?int $size): int => (int) $size * 2);

        return (int) ($uploads + $accountDownloads + $nodeDownloads);
    }

    protected function freeBytes(): float|false
    {
        return @disk_free_space(Storage::disk(config('filesystems.panel'))->path(''));
    }
}
