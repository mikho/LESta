<?php

namespace App\Contracts;

use App\Models\ProvisioningOperation;

/**
 * Something that follows from an operation's result: a certificate order once a site applies, a
 * backup row once its archive is written, a webhook event. Listed in
 * App\Actions\Provisioning\CompletesProvisioningOperation::HANDLERS, which runs every handler for
 * every finished operation, in the transaction that stores the result; a handler returns at once
 * for an operation that is not its own.
 */
interface OperationCompletionHandler
{
    public function handle(ProvisioningOperation $operation): void;
}
