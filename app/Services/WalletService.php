<?php

namespace App\Services;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Exceptions\DomainException;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\InvalidRecipientException;
use App\Exceptions\TemporaryPaymentException;
use App\Jobs\RecordAuditLogJob;
use App\Jobs\SendTransferNotificationJob;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Payments\PaymentGateway;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

class WalletService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly FailureClassifier $classifier,
        private readonly PaymentRetryService $retry,
    ) {}

    // ---------------------------------------------------------------------
    // Public operations (initial, synchronous attempts)
    // ---------------------------------------------------------------------

    public function deposit(User $user, int $amountMinor, ?string $idempotencyKey = null): Transaction
    {
        $wallet = $user->wallet()->firstOrFail();

        return $this->initiate(TransactionType::Deposit, $user, null, $wallet->id, $amountMinor, $wallet->currency, false, false, $idempotencyKey);
    }

    public function withdraw(User $user, int $amountMinor, ?string $idempotencyKey = null): Transaction
    {
        $wallet = $user->wallet()->firstOrFail();

        return $this->initiate(TransactionType::Withdraw, $user, $wallet->id, null, $amountMinor, $wallet->currency, false, false, $idempotencyKey);
    }

    public function transfer(User $user, int $toUserId, int $amountMinor, bool $autoRetry, ?string $idempotencyKey = null): Transaction
    {
        $fromWallet = $user->wallet()->firstOrFail();
        $toWallet = $this->resolveRecipientWallet($user, $toUserId, $fromWallet);

        return $this->initiate(TransactionType::Transfer, $user, $fromWallet->id, $toWallet->id, $amountMinor, $fromWallet->currency, $autoRetry, true, $idempotencyKey);
    }

    // ---------------------------------------------------------------------
    // The locked money core — reused by the initial attempt AND the scheduler retry.
    // ---------------------------------------------------------------------

    /**
     * Apply the money movement atomically. Idempotent on the transaction's status: a re-run of a
     * completed/failed payment is a guarded no-op, which is the at-most-once guarantee (replacing the
     * removed ledger uniqueness backstop). Balance mutation and status='completed' commit together.
     */
    public function applyMovement(int $transactionId): void
    {
        DB::transaction(function () use ($transactionId) {
            /** @var Transaction $tx */
            $tx = Transaction::lockForUpdate()->findOrFail($transactionId);

            // At-most-once guard.
            if ($tx->status->isTerminal()) {
                return;
            }

            // Lock the affected wallets in ascending id order (de-duplicated) to avoid deadlock cycles.
            $ids = collect([$tx->from_wallet_id, $tx->to_wallet_id])->filter()->unique()->sort()->values();

            /** @var \Illuminate\Support\Collection<int, Wallet> $wallets */
            $wallets = Wallet::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($tx->from_wallet_id) {
                $from = $wallets[$tx->from_wallet_id];
                // Funds check AFTER acquiring the lock, against the fresh row.
                if ($from->balance_minor < $tx->amount_minor) {
                    throw new InsufficientFundsException();
                }
                $from->balance_minor -= $tx->amount_minor;
                $from->version++;
                $from->save();
                $tx->from_balance_after_minor = $from->balance_minor;
            }

            if ($tx->to_wallet_id) {
                $to = $wallets[$tx->to_wallet_id];
                $to->balance_minor += $tx->amount_minor;
                $to->version++;
                $to->save();
                $tx->to_balance_after_minor = $to->balance_minor;
            }

            $tx->status = TransactionStatus::Completed;
            $tx->completed_at = now();
            $tx->last_error_code = null;
            $tx->failure_reason = null;
            $tx->save();
        }, attempts: 3); // absorb transient deadlocks immediately before falling back to scheduler retry
    }

    /** Gateway authorization + the locked money move. Throws on failure; used by the retry job too. */
    public function attemptPayment(Transaction $tx): void
    {
        $this->gateway->authorize($tx);
        $this->applyMovement($tx->id);
    }

    /** Audit + notification side effects on success. Shared by the initial attempt and retry success. */
    public function recordSuccess(Transaction $tx): void
    {
        RecordAuditLogJob::dispatch($tx->id, $tx->type->value.'.completed', [
            'amount_minor' => $tx->amount_minor,
            'from_wallet_id' => $tx->from_wallet_id,
            'to_wallet_id' => $tx->to_wallet_id,
            'attempts' => $tx->attempts,
        ])->afterCommit();

        if ($tx->type === TransactionType::Transfer) {
            SendTransferNotificationJob::dispatch($tx->id)->afterCommit();
        }
    }

    // ---------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------

    /**
     * Create (or resume, if the idempotency key was already used) the transaction, then drive it.
     * Because (initiator_user_id, idempotency_key) is UNIQUE, a duplicate request — even a stale-lock
     * reclaim or a crash-window retry — can never create a second money-moving transaction.
     */
    private function initiate(
        TransactionType $type,
        User $user,
        ?int $fromWalletId,
        ?int $toWalletId,
        int $amountMinor,
        string $currency,
        bool $autoRetry,
        bool $useGateway,
        ?string $idempotencyKey,
    ): Transaction {
        if ($idempotencyKey !== null) {
            $existing = $this->findByKey($user->id, $idempotencyKey);
            if ($existing) {
                return $this->resume($existing, $useGateway);
            }
        }

        try {
            $tx = $this->createTransaction($type, $user->id, $fromWalletId, $toWalletId, $amountMinor, $currency, $autoRetry, $idempotencyKey);
        } catch (QueryException $e) {
            // A concurrent duplicate won the create — resume that transaction instead of double-moving money.
            if ($idempotencyKey !== null && $this->isUniqueViolation($e)) {
                return $this->resume($this->findByKey($user->id, $idempotencyKey), $useGateway);
            }
            throw $e;
        }

        return $this->runInitial($tx, $useGateway);
    }

    /** Resume an already-existing transaction for a duplicate request without moving money twice. */
    private function resume(Transaction $tx, bool $useGateway): Transaction
    {
        return match ($tx->status) {
            TransactionStatus::Completed => $tx,                               // replay
            TransactionStatus::Failed => throw $this->failureException($tx),   // re-surface the same error
            TransactionStatus::Processing, TransactionStatus::RetryScheduled => $tx, // in flight; return current state
            TransactionStatus::Pending => $this->runInitial($tx, $useGateway), // crashed before first attempt; re-drive
        };
    }

    private function runInitial(Transaction $tx, bool $useGateway): Transaction
    {
        try {
            $useGateway ? $this->attemptPayment($tx) : $this->applyMovement($tx->id);
        } catch (Throwable $e) {
            return $this->handleInitialFailure($tx, $e);
        }

        $tx->refresh();
        $this->recordSuccess($tx);

        return $tx;
    }

    private function handleInitialFailure(Transaction $tx, Throwable $e): Transaction
    {
        // Transient + opted into auto-retry: hand off to the scheduler, return 202-style "accepted".
        if ($this->classifier->isTemporary($e) && $tx->auto_retry && $tx->attempts < $tx->max_attempts) {
            $this->retry->scheduleRetry($tx, $e);

            return $tx->refresh();
        }

        // Permanent, or transient without auto-retry: record a failed attempt and surface the error.
        // No failure notification here — the caller already gets a clear error response.
        $this->retry->markFailed($tx, $e, notify: false);

        throw $e;
    }

    private function failureException(Transaction $tx): DomainException
    {
        return match ($tx->last_error_code) {
            'INSUFFICIENT_FUNDS' => new InsufficientFundsException(),
            'INVALID_RECIPIENT' => new InvalidRecipientException(),
            default => new TemporaryPaymentException(),
        };
    }

    private function resolveRecipientWallet(User $user, int $toUserId, Wallet $fromWallet): Wallet
    {
        if ($toUserId === $user->id) {
            throw new InvalidRecipientException('You cannot transfer to your own wallet.');
        }

        $recipient = User::find($toUserId);
        $toWallet = $recipient?->wallet()->first();

        if (! $toWallet) {
            throw new InvalidRecipientException('Recipient wallet not found.');
        }

        if ($toWallet->currency !== $fromWallet->currency) {
            throw new InvalidRecipientException('Recipient wallet currency does not match.');
        }

        return $toWallet;
    }

    private function findByKey(int $userId, string $key): ?Transaction
    {
        return Transaction::where('initiator_user_id', $userId)->where('idempotency_key', $key)->first();
    }

    private function createTransaction(
        TransactionType $type,
        int $initiatorId,
        ?int $fromWalletId,
        ?int $toWalletId,
        int $amountMinor,
        string $currency,
        bool $autoRetry,
        ?string $idempotencyKey,
    ): Transaction {
        return Transaction::create([
            'type' => $type,
            'idempotency_key' => $idempotencyKey,
            'status' => TransactionStatus::Pending,
            'initiator_user_id' => $initiatorId,
            'from_wallet_id' => $fromWalletId,
            'to_wallet_id' => $toWalletId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'auto_retry' => $autoRetry,
            // Set explicitly so the in-memory model reflects them immediately (DB defaults are not
            // loaded back into the instance, which would make attempts/max_attempts null).
            'attempts' => 0,
            'max_attempts' => 3,
        ]);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062 || (string) $e->getCode() === '23000';
    }
}
