<?php

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Exceptions\InsufficientFundsException;
use App\Exceptions\TemporaryPaymentException;
use App\Jobs\RetryPaymentJob;
use App\Models\Transaction;
use App\Services\Payments\PaymentGateway;
use App\Services\PaymentRetryService;
use App\Services\WalletService;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FlakyPaymentGateway;
use Tests\TestCase;

/** Requirement 11: optional auto-retry, max 3 attempts, temporary failures only, notify on outcome. */
class AutoRetryTest extends TestCase
{
    private function useGateway(int $failTimes, bool $permanent = false): void
    {
        $this->app->instance(PaymentGateway::class, new FlakyPaymentGateway($failTimes, $permanent));
    }

    private function service(): WalletService
    {
        return $this->app->make(WalletService::class);
    }

    public function test_a_temporary_failure_schedules_a_retry_without_moving_money(): void
    {
        $this->useGateway(failTimes: 1);
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        $tx = $this->service()->transfer($alice, $bob->id, 3000, autoRetry: true);

        $this->assertSame(TransactionStatus::RetryScheduled, $tx->status);
        $this->assertNotNull($tx->next_retry_at);
        $this->assertSame(10000, $this->balanceOf($alice));
        $this->assertSame(0, $this->balanceOf($bob));
    }

    public function test_retry_succeeds_and_moves_money_exactly_once(): void
    {
        $this->useGateway(failTimes: 1); // fail once, then succeed
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        $tx = $this->service()->transfer($alice, $bob->id, 3000, autoRetry: true);
        $this->assertSame(TransactionStatus::RetryScheduled, $tx->status);

        $this->travel(2)->minutes();
        Artisan::call('payments:process-retries');

        $tx->refresh();
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertSame(1, $tx->attempts);
        // Money moved exactly once.
        $this->assertSame(7000, $this->balanceOf($alice));
        $this->assertSame(3000, $this->balanceOf($bob));
        $this->assertSame(7000, (int) $tx->from_balance_after_minor);
        $this->assertSame(3000, (int) $tx->to_balance_after_minor);
        // Success notification ("payment went through").
        $this->assertDatabaseHas('audit_logs', ['transaction_id' => $tx->id, 'action' => 'notified.completed']);
    }

    public function test_payment_fails_after_three_exhausted_retries(): void
    {
        $this->useGateway(failTimes: 99); // always temporary-fail
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        $tx = $this->service()->transfer($alice, $bob->id, 3000, autoRetry: true);

        for ($i = 0; $i < 3; $i++) {
            $this->travel(20)->minutes();
            Artisan::call('payments:process-retries');
        }

        $tx->refresh();
        $this->assertSame(TransactionStatus::Failed, $tx->status);
        $this->assertSame(3, $tx->attempts);
        // No money ever moved.
        $this->assertSame(10000, $this->balanceOf($alice));
        $this->assertSame(0, $this->balanceOf($bob));
        // Failure was audited and a failure notification sent.
        $this->assertDatabaseHas('audit_logs', ['transaction_id' => $tx->id, 'action' => 'transfer.failed']);
        $this->assertDatabaseHas('audit_logs', ['transaction_id' => $tx->id, 'action' => 'notified.failed']);
    }

    public function test_a_permanent_failure_is_never_retried(): void
    {
        $alice = $this->makeUser(1000); // insufficient for a 5000 transfer -> permanent
        $bob = $this->makeUser(0);

        try {
            $this->service()->transfer($alice, $bob->id, 5000, autoRetry: true);
            $this->fail('Expected InsufficientFundsException.');
        } catch (InsufficientFundsException) {
            // expected
        }

        $tx = Transaction::latest('id')->firstOrFail();
        $this->assertSame(TransactionStatus::Failed, $tx->status);
        $this->assertSame(0, $tx->attempts);
        $this->assertNull($tx->next_retry_at);
        $this->assertSame(0, Transaction::where('status', 'retry_scheduled')->count());
        $this->assertSame(1000, $this->balanceOf($alice));
    }

    public function test_a_double_dispatched_retry_is_claimed_once(): void
    {
        $this->useGateway(failTimes: 0); // succeeds when attempted
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        // A payment already sitting in the retry queue.
        $tx = Transaction::create([
            'type' => 'transfer', 'status' => TransactionStatus::RetryScheduled,
            'initiator_user_id' => $alice->id, 'from_wallet_id' => $alice->wallet->id, 'to_wallet_id' => $bob->wallet->id,
            'amount_minor' => 3000, 'currency' => 'INR', 'auto_retry' => true,
            'attempts' => 0, 'max_attempts' => 3, 'next_retry_at' => now()->subMinute(),
        ]);

        // Two overlapping scheduler ticks dispatch the same row. The atomic claim lets only one run.
        RetryPaymentJob::dispatchSync($tx->id);
        RetryPaymentJob::dispatchSync($tx->id);

        $tx->refresh();
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertSame(1, $tx->attempts);             // incremented exactly once
        $this->assertSame(7000, $this->balanceOf($alice)); // money moved exactly once
        $this->assertSame(3000, $this->balanceOf($bob));
    }

    public function test_failure_handlers_cannot_clobber_a_completed_transaction(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        $tx = app(WalletService::class)->transfer($alice, $bob->id, 3000, autoRetry: true);
        $this->assertSame(TransactionStatus::Completed, $tx->status);

        // A stale duplicate-driver whose applyMovement timed out would call these on a now-Completed row.
        // They must be guarded no-ops, otherwise the scheduler would re-run and double-spend.
        $retry = app(PaymentRetryService::class);
        $retry->scheduleRetry($tx, new TemporaryPaymentException());
        $this->assertSame('completed', $tx->fresh()->status->value);

        $retry->markFailed($tx, new TemporaryPaymentException(), notify: true);
        $this->assertSame('completed', $tx->fresh()->status->value);

        // Money still moved exactly once; no spurious failure notification.
        $this->assertSame(7000, $this->balanceOf($alice));
        $this->assertSame(3000, $this->balanceOf($bob));
        $this->assertSame(0, Transaction::where('status', 'retry_scheduled')->count());
    }

    public function test_scheduler_reaps_a_stuck_processing_payment(): void
    {
        $this->useGateway(failTimes: 0); // the recovered retry will succeed
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        // A row a worker claimed (processing) then crashed on, stale for >5 minutes.
        $tx = Transaction::create([
            'type' => 'transfer', 'status' => TransactionStatus::Processing,
            'initiator_user_id' => $alice->id, 'from_wallet_id' => $alice->wallet->id, 'to_wallet_id' => $bob->wallet->id,
            'amount_minor' => 3000, 'currency' => 'INR', 'auto_retry' => true,
            'attempts' => 1, 'max_attempts' => 3, 'next_retry_at' => null,
        ]);
        Transaction::where('id', $tx->id)->update(['updated_at' => now()->subMinutes(10)]);

        Artisan::call('payments:process-retries'); // reaper -> retry_scheduled -> dispatched -> completed

        $tx->refresh();
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertSame(7000, $this->balanceOf($alice));
    }

    public function test_reapplying_a_completed_payment_is_a_no_op(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        $tx = $this->service()->transfer($alice, $bob->id, 3000, autoRetry: false);
        $this->assertSame(TransactionStatus::Completed, $tx->status);
        $this->assertSame(7000, $this->balanceOf($alice));

        // Crash-safety: a re-run of the same completed transaction must not move money again.
        $this->service()->applyMovement($tx->id);

        $this->assertSame(7000, $this->balanceOf($alice));
        $this->assertSame(3000, $this->balanceOf($bob));
    }
}
