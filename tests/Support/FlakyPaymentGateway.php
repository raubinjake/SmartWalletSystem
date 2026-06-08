<?php

namespace Tests\Support;

use App\Exceptions\InvalidRecipientException;
use App\Exceptions\TemporaryPaymentException;
use App\Models\Transaction;
use App\Services\Payments\PaymentGateway;

/**
 * Test gateway that fails its first N authorize() calls, then succeeds — used to exercise the
 * auto-retry path. `$permanent` makes those failures non-retryable instead.
 */
class FlakyPaymentGateway implements PaymentGateway
{
    public int $calls = 0;

    public function __construct(
        public int $failTimes = 0,
        public bool $permanent = false,
    ) {}

    public function authorize(Transaction $transaction): void
    {
        $this->calls++;

        if ($this->calls <= $this->failTimes) {
            throw $this->permanent
                ? new InvalidRecipientException('Gateway permanently rejected the payment.')
                : new TemporaryPaymentException();
        }
    }
}
