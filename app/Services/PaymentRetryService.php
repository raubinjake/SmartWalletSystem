<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Jobs\RecordAuditLogJob;
use App\Jobs\SendTransferNotificationJob;
use App\Models\Transaction;
use Throwable;

/**
 * Owns the payment state-machine transitions for the auto-retry feature. It never touches wallet
 * balances (that is WalletService's locked core) — it only moves a transaction between
 * retry_scheduled / failed and fires the audit + notification side effects on terminal transitions.
 *
 * CRITICAL: every transition here is a status-GUARDED conditional UPDATE that refuses to move a row
 * out of a terminal state. Without this, a stale in-memory $tx (e.g. a duplicate driver whose
 * applyMovement timed out on the lock while the original driver committed) could clobber a Completed
 * transaction back to RetryScheduled and the scheduler would move the money a second time.
 */
class PaymentRetryService
{
    /** Backoff per upcoming retry number (1st retry waits 1m, 2nd 5m, 3rd 15m). */
    private const BACKOFF_MINUTES = [1 => 1, 2 => 5, 3 => 15];

    public function __construct(private readonly FailureClassifier $classifier) {}

    /**
     * Schedule the next automatic retry. `attempts` counts retries already performed; the initial
     * synchronous attempt is not counted. No-op if the row already reached a terminal state.
     */
    public function scheduleRetry(Transaction $tx, ?Throwable $e): void
    {
        $upcoming = $tx->attempts + 1;
        $delay = self::BACKOFF_MINUTES[$upcoming] ?? 15;

        $affected = $this->nonTerminal($tx)->update([
            'status' => TransactionStatus::RetryScheduled->value,
            'next_retry_at' => now()->addMinutes($delay),
            'last_error_code' => $e ? $this->classifier->codeFor($e) : null,
            'failure_reason' => $this->reason($e),
            'updated_at' => now(),
        ]);

        if ($affected > 0) {
            $tx->refresh();
        }
    }

    /**
     * Mark a payment permanently failed. `$notify` is true only when this is the end of the auto-retry
     * road (exhausted retries) — a synchronous permanent rejection already returns an error to the caller.
     * No-op (and no side effects) if the row already reached a terminal state.
     */
    public function markFailed(Transaction $tx, ?Throwable $e, bool $notify = false): void
    {
        $affected = $this->nonTerminal($tx)->update([
            'status' => TransactionStatus::Failed->value,
            'failed_at' => now(),
            'next_retry_at' => null,
            'last_error_code' => $e ? $this->classifier->codeFor($e) : null,
            'failure_reason' => $this->reason($e),
            'updated_at' => now(),
        ]);

        if ($affected === 0) {
            return; // already terminal — never override a completed payment or re-notify
        }

        $tx->refresh();

        RecordAuditLogJob::dispatch(
            $tx->id,
            $tx->type->value.'.failed',
            ['error' => $e ? $this->classifier->codeFor($e) : null, 'attempts' => $tx->attempts],
        )->afterCommit();

        if ($notify) {
            SendTransferNotificationJob::dispatch($tx->id)->afterCommit();
        }
    }

    /** A query for this row that only matches when it is NOT already terminal (completed/failed). */
    private function nonTerminal(Transaction $tx): \Illuminate\Database\Eloquent\Builder
    {
        return Transaction::where('id', $tx->id)->whereNotIn('status', [
            TransactionStatus::Completed->value,
            TransactionStatus::Failed->value,
        ]);
    }

    /** failure_reason is VARCHAR(255); QueryException messages embed the SQL and can overflow it. */
    private function reason(?Throwable $e): ?string
    {
        return $e ? mb_substr($e->getMessage(), 0, 255) : null;
    }
}
