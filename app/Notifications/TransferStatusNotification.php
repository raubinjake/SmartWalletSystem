<?php

namespace App\Notifications;

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Notifies a participant about a transfer's outcome. Sent inline from within an already-queued job,
 * so it is intentionally NOT ShouldQueue.
 */
class TransferStatusNotification extends Notification
{
    use Queueable;

    public function __construct(public Transaction $transaction) {}

    /** @return array<int,string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string,mixed> */
    public function toArray(object $notifiable): array
    {
        $tx = $this->transaction;

        return [
            'transaction_uuid' => $tx->uuid,
            'type' => $tx->type->value,
            'status' => $tx->status->value,
            'amount_minor' => $tx->amount_minor,
            'currency' => $tx->currency,
            'message' => $this->message(),
        ];
    }

    private function message(): string
    {
        $amount = number_format($this->transaction->amount_minor / 100, 2);

        return match ($this->transaction->status) {
            TransactionStatus::Completed => "Your payment of {$this->transaction->currency} {$amount} went through.",
            TransactionStatus::Failed => "Your payment of {$this->transaction->currency} {$amount} could not be completed.",
            default => "Your payment of {$this->transaction->currency} {$amount} is being processed.",
        };
    }
}
