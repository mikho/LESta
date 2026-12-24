<?php

namespace App\Console\Commands;

use App\Enums\ProvisioningStatus;
use App\Models\ProvisioningOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * What the file manager and the log viewer read from a node (a file's content, log lines) is kept on
 * the operation only for the minutes in config/retention.php: the page reads it within seconds, and
 * every read of a file of a few MB adds about 10 MB to the panel database (scan F41). provisioning:prune
 * clears every other capability's read-back data after a day. Also takes the content out of finished
 * uploads that ClearsFileManagerUpload has not seen (finished before it existed).
 */
class PruneFileManagerData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'provisioning:prune-file-data';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clear what the file manager read from a node, and finished uploads\' content, from their operations.';

    /** A payload longer than this (encrypted) may still hold an upload's content. */
    private const int PAYLOAD_WITH_CONTENT_LENGTH = 2048;

    public function handle(): int
    {
        $finished = array_map(
            fn (ProvisioningStatus $status): string => $status->value,
            array_filter(ProvisioningStatus::cases(), fn (ProvisioningStatus $status): bool => ! in_array($status, [ProvisioningStatus::Pending, ProvisioningStatus::Dispatched], true)),
        );

        $cleared = DB::table('provisioning_operations')
            ->where('capability', 'files.manager.v1')
            ->whereNotNull('data')
            ->whereIn('status', $finished)
            ->where('updated_at', '<', now()->subMinutes((int) config('retention.file_data_minutes')))
            ->update(['data' => null]);

        $uploads = 0;

        ProvisioningOperation::query()
            ->where('capability', 'files.manager.v1')
            ->whereIn('status', $finished)
            ->whereRaw('LENGTH(payload) > ?', [self::PAYLOAD_WITH_CONTENT_LENGTH])
            ->eachById(function (ProvisioningOperation $operation) use (&$uploads): void {
                if (($operation->payload['content_base64'] ?? '') === '') {
                    return;
                }

                $operation->payload = [...$operation->payload, 'content_base64' => ''];
                $operation->save();
                $uploads++;
            });

        $this->info("Cleared read-back data on {$cleared} and upload content on {$uploads} file manager operation(s).");

        return self::SUCCESS;
    }
}
