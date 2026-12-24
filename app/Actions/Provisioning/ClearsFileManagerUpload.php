<?php

namespace App\Actions\Provisioning;

use App\Contracts\OperationCompletionHandler;
use App\Models\ProvisioningOperation;

/**
 * Once a file manager upload or overwrite has finished, applied or not, the file's content is taken
 * out of the operation's payload: the node has written it (or never will), and nothing reads it
 * again. Kept, every upload stayed in the panel database for the operation's whole retention (scan F14).
 */
class ClearsFileManagerUpload implements OperationCompletionHandler
{
    public function handle(ProvisioningOperation $operation): void
    {
        if ($operation->capability !== 'files.manager.v1' || ($operation->payload['content_base64'] ?? '') === '') {
            return;
        }

        $operation->payload = [...$operation->payload, 'content_base64' => ''];
        $operation->save();
    }
}
