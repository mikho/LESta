<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The operation signer refused to sign an operation. $reason is its error code (invalid_payload,
 * unknown_operation, invalid_node, malformed, too_large, not_allowed, internal).
 */
class OperationSignRefusedException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
