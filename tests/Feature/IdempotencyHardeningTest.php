<?php

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\WalletService;
use Tests\TestCase;

/**
 * Regression tests for the audit findings: source-level idempotency (UNIQUE(initiator_user_id, key))
 * guarantees at-most-once money even when the middleware bookkeeping is bypassed (stale-lock reclaim,
 * crash between the money commit and the key's completion, or a duplicate re-running the operation).
 */
class IdempotencyHardeningTest extends TestCase
{
    public function test_rerunning_a_transfer_with_the_same_key_never_double_spends(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        $service = app(WalletService::class);

        $first = $service->transfer($alice, $bob->id, 3000, autoRetry: false, idempotencyKey: 'same-key');
        $this->assertSame(TransactionStatus::Completed, $first->status);
        $this->assertSame(7000, $this->balanceOf($alice));

        // Simulate the stale-reclaim / crash-window retry: the SAME operation runs again with the same key.
        $second = $service->transfer($alice, $bob->id, 3000, autoRetry: false, idempotencyKey: 'same-key');

        // Resolves to the same transaction; money moved exactly once.
        $this->assertSame($first->uuid, $second->uuid);
        $this->assertSame(1, Transaction::count());
        $this->assertSame(7000, $this->balanceOf($alice));
        $this->assertSame(3000, $this->balanceOf($bob));
    }

    public function test_replaying_a_failed_operation_resurfaces_the_same_error_without_side_effects(): void
    {
        $alice = $this->makeUser(1000);
        $bob = $this->makeUser(0);
        $service = app(WalletService::class);

        try {
            $service->withdraw($alice, 5000, idempotencyKey: 'wd-key');
            $this->fail('Expected InsufficientFundsException.');
        } catch (\App\Exceptions\InsufficientFundsException) {
        }

        // The retry of a permanently-failed op re-surfaces the same error and creates no new transaction.
        try {
            $service->withdraw($alice, 5000, idempotencyKey: 'wd-key');
            $this->fail('Expected InsufficientFundsException on replay.');
        } catch (\App\Exceptions\InsufficientFundsException) {
        }

        $this->assertSame(1, Transaction::count());
        $this->assertSame(1000, $this->balanceOf($alice));
    }

    public function test_a_thrown_operation_releases_the_idempotency_key_so_retries_are_not_blocked(): void
    {
        $alice = $this->makeUser(1000);
        $bob = $this->makeUser(0);
        \Laravel\Sanctum\Sanctum::actingAs($alice);

        // First attempt fails (insufficient funds) -> the key must not be left dangling in_progress.
        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 5000], ['Idempotency-Key' => 'k'])
            ->assertStatus(422);

        // A later legitimate request with the SAME key is not blocked by a stale 409.
        $this->assertDatabaseMissing('idempotency_keys', ['key' => 'k', 'status' => 'in_progress']);
        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 5000], ['Idempotency-Key' => 'k'])
            ->assertStatus(422);
    }
}
