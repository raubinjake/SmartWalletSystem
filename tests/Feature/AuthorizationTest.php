<?php

namespace Tests\Feature;

use App\Models\Transaction;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Requirement 7: a user may only access their own wallet and transactions. */
class AuthorizationTest extends TestCase
{
    public function test_a_third_party_cannot_read_someone_elses_transaction(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        $carol = $this->makeUser(0);

        Sanctum::actingAs($alice);
        $uuid = $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 1000], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->json('data.uuid');

        // Outsider -> 403.
        Sanctum::actingAs($carol);
        $this->getJson("/api/transfers/{$uuid}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'UNAUTHORIZED_WALLET');

        // Participant (recipient) and initiator -> allowed.
        Sanctum::actingAs($bob);
        $this->getJson("/api/transfers/{$uuid}")->assertOk();
        Sanctum::actingAs($alice);
        $this->getJson("/api/transfers/{$uuid}")->assertOk();
    }

    public function test_wallet_endpoint_only_returns_callers_own_wallet(): void
    {
        $alice = $this->makeUser(4200);
        $bob = $this->makeUser(999);

        Sanctum::actingAs($bob);
        $this->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.id', $bob->wallet->id)
            ->assertJsonPath('data.balance_minor', 999);
    }

    public function test_transaction_history_only_shows_own_transactions(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        Sanctum::actingAs($alice);
        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 1000], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        // Bob sees the transfer he received; nothing else.
        Sanctum::actingAs($bob);
        $data = $this->getJson('/api/wallet/transactions')->assertOk()->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($bob->wallet->id, $data[0]['to_wallet_id']);
        $this->assertSame(Transaction::count(), 1);
    }
}
