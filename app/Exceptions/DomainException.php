<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Base for all business-rule failures. Carries a stable machine error code and the HTTP status
 * the central handler should return, plus whether the failure is a *temporary* condition that the
 * auto-retry machinery may retry. Permanent failures (insufficient funds, validation) are never retried.
 */
abstract class DomainException extends RuntimeException
{
    abstract public function errorCode(): string;

    abstract public function statusCode(): int;

    public function isRetryable(): bool
    {
        return false;
    }
}
