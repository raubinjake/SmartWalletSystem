<?php

namespace App\Exceptions;

/**
 * A transient failure (e.g. an external authorization timeout). Eligible for auto-retry when the
 * payment has auto_retry enabled. Used by the injectable PaymentGateway to simulate flaky processing.
 */
class TemporaryPaymentException extends DomainException
{
    protected $message = 'The payment could not be processed right now. Please retry.';

    public function errorCode(): string
    {
        return 'PAYMENT_TEMPORARILY_UNAVAILABLE';
    }

    public function statusCode(): int
    {
        return 503;
    }

    public function isRetryable(): bool
    {
        return true;
    }
}
