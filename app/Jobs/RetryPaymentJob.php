<?php

namespace App\Jobs;

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\FailureClassifier;
use App\Services\PaymentRetryService;
use App\Services\WalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Executes one auto-retry attempt for a scheduled payment. Re-runs the SAME transaction row through
 * the locked money core (WalletService::attemptPayment) — never the HTTP idempotency replay path —
 * so the transaction status guard guarantees the money moves at most once.
 *
 * tries = 1: the retry cadence is owned by the scheduler (with backoff), not the queue worker, and
 * handle() never throws (it classifies and records outcomes itself).
 */
class RetryPaymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $transactionId) {}

    public function handle(WalletService $wallet, PaymentRetryService $retry, FailureClassifier $classifier): void
    {
        // Atomically claim the row: retry_scheduled -> processing, incrementing attempts exactly once.
        // If a second dispatch (overlapping scheduler ticks) races us, it updates 0 rows and exits — so
        // attempts can't be over-incremented and the gateway is never double-authorized for one retry.
        $claimed = Transaction::where('id', $this->transactionId)
            ->where('status', TransactionStatus::RetryScheduled->value)
            ->update([
                'status' => TransactionStatus::Processing->value,
                'attempts' => DB::raw('attempts + 1'),
                'next_retry_at' => null,
                'updated_at' => now(), // lets the scheduler's reaper detect a crashed-mid-retry row
            ]);

        if ($claimed === 0) {
            return; // another worker already owns this retry
        }

        $tx = Transaction::findOrFail($this->transactionId);

        try {
            $wallet->attemptPayment($tx);
        } catch (Throwable $e) {
            if ($classifier->isTemporary($e) && $tx->attempts < $tx->max_attempts) {
                $retry->scheduleRetry($tx, $e);
            } else {
                // Permanent failure, or the final retry has been exhausted -> notify the user.
                $retry->markFailed($tx, $e, notify: true);
            }

            return;
        }

        $tx->refresh();
        $wallet->recordSuccess($tx); // "your payment went through" notification + audit
    }
}
