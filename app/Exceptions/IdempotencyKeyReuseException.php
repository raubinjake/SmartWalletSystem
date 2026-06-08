<?php

namespace App\Exceptions;

/** The idempotency key was reused with a different request payload. */
class IdempotencyKeyReuseException extends DomainException
{
    protected $message = 'This idempotency key was already used with a different request.';

    public function errorCode(): string
    {
        return 'IDEMPOTENCY_KEY_REUSE';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
