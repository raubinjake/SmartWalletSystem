<?php

namespace App\Exceptions;

/** A mutating money request was sent without the required Idempotency-Key header. */
class IdempotencyKeyRequiredException extends DomainException
{
    protected $message = 'The Idempotency-Key header is required for this request.';

    public function errorCode(): string
    {
        return 'IDEMPOTENCY_KEY_REQUIRED';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
