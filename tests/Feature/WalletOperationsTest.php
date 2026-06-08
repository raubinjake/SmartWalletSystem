<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Requirements 3 (deposit/withdraw/transfer) and 9 (validation + clear errors). */
class WalletOperationsTest extends TestCase
{
    private function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    public function test_deposit_increases_balance_and_records_a_transaction(): void
    {
        $user = $this->makeUser(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/deposit', ['amount_minor' => 5000], $this->key())
            ->assertCreated()
            ->assertJsonPath('data.type', 'deposit')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.amount_minor', 5000);

        $this->assertSame(5000, $this->balanceOf($user));
        $this->assertDatabaseHas('transactions', ['type' => 'deposit', 'amount_minor' => 5000, 'status' => 'completed']);
    }

    public function test_withdraw_decreases_balance(): void
    {
        $user = $this->makeUser(5000);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/withdraw', ['amount_minor' => 2000], $this->key())->assertCreated();

        $this->assertSame(3000, $this->balanceOf($user));
    }

    public function test_withdraw_beyond_balance_is_rejected_and_leaves_balance_untouched(): void
    {
        $user = $this->makeUser(1000);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/withdraw', ['amount_minor' => 5000], $this->key())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_FUNDS');

        $this->assertSame(1000, $this->balanceOf($user));
    }

    public function test_transfer_moves_money_and_conserves_total(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        Sanctum::actingAs($alice);

        $totalBefore = $this->balanceOf($alice) + $this->balanceOf($bob);

        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 3000], $this->key())
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.from_balance_after_minor', 7000)
            // The recipient's resulting balance is private to the sender.
            ->assertJsonPath('data.to_balance_after_minor', null);

        $this->assertSame(7000, $this->balanceOf($alice));
        $this->assertSame(3000, $this->balanceOf($bob));
        // Conservation: a transfer never creates or destroys money.
        $this->assertSame($totalBefore, $this->balanceOf($alice) + $this->balanceOf($bob));
    }

    public function test_transfer_beyond_balance_moves_no_money(): void
    {
        $alice = $this->makeUser(1000);
        $bob = $this->makeUser(0);
        Sanctum::actingAs($alice);

        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 5000], $this->key())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INSUFFICIENT_FUNDS');

        $this->assertSame(1000, $this->balanceOf($alice));
        $this->assertSame(0, $this->balanceOf($bob));
    }

    public function test_self_transfer_is_rejected(): void
    {
        $alice = $this->makeUser(5000);
        Sanctum::actingAs($alice);

        $this->postJson('/api/transfers', ['to_user_id' => $alice->id, 'amount_minor' => 100], $this->key())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECIPIENT');

        $this->assertSame(5000, $this->balanceOf($alice));
    }

    public function test_non_positive_amounts_are_rejected(): void
    {
        $user = $this->makeUser(5000);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/deposit', ['amount_minor' => 0], $this->key())
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->postJson('/api/wallet/deposit', ['amount_minor' => -100], $this->key())
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->assertSame(0, Transaction::count());
    }
}
