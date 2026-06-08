<?php

namespace App\Exceptions;

class InsufficientFundsException extends DomainException
{
    protected $message = 'Insufficient funds for this operation.';

    public function errorCode(): string
    {
        return 'INSUFFICIENT_FUNDS';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
