<?php

namespace App\Exceptions;

/** A request with the same idempotency key is still being processed. */
class IdempotencyConflictException extends DomainException
{
    protected $message = 'A request with this idempotency key is already in progress.';

    public function errorCode(): string
    {
        return 'REQUEST_IN_PROGRESS';
    }

    public function statusCode(): int
    {
        return 409;
    }
}
