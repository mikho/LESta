<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The operation signer did not answer: nothing can be sent to a node until it does.
 */
class OperationSignerUnavailableException extends RuntimeException {}
