<?php

namespace App\Exceptions;

class InvalidRecipientException extends DomainException
{
    protected $message = 'The transfer recipient is invalid.';

    public function errorCode(): string
    {
        return 'INVALID_RECIPIENT';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
