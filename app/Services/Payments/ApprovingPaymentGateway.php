<?php

namespace App\Services\Payments;

use App\Models\Transaction;

/** Default gateway: internal transfers are always authorized. */
class ApprovingPaymentGateway implements PaymentGateway
{
    public function authorize(Transaction $transaction): void
    {
        // No external processor for internal wallet movements — always approve.
    }
}
