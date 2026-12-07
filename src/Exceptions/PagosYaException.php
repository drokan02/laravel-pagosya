<?php

namespace Drokan\PagosYa\Exceptions;

use RuntimeException;

class PagosYaException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null, public readonly ?string $apiError = null)
    {
        parent::__construct($message, $httpStatus ?? 0);
    }
}
