<?php

namespace App\Services\Payments;

use App\Models\Transaction;

/**
 * Seam for an external payment processor. For internal wallet movements this is the place a real PSP
 * would plug in; the default implementation always approves. Tests bind a flaky implementation to
 * exercise the auto-retry machinery, since the only transient failures in a pure-internal transfer
 * are DB deadlocks (which are handled separately).
 */
interface PaymentGateway
{
    /**
     * Authorize the payment. Throw App\Exceptions\TemporaryPaymentException for a transient failure
     * (retryable) or any other DomainException for a permanent failure.
     */
    public function authorize(Transaction $transaction): void;
}
