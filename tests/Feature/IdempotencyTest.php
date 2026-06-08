<?php

namespace Tests\Feature;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\IdempotencyKeyReuseException;
use App\Models\IdempotencyKey;
use App\Models\Transaction;
use App\Services\IdempotencyService;
use Illuminate\Database\QueryException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Requirement 6: repeated/retried requests must not move money more than once. */
class IdempotencyTest extends TestCase
{
    public function test_replaying_the_same_key_moves_money_only_once(): void
    {
        $user = $this->makeUser(0);
        Sanctum::actingAs($user);

        $first = $this->postJson('/api/wallet/deposit', ['amount_minor' => 5000], ['Idempotency-Key' => 'dep-1']);
        $first->assertCreated();

        $second = $this->postJson('/api/wallet/deposit', ['amount_minor' => 5000], ['Idempotency-Key' => 'dep-1']);
        $second->assertCreated();
        $second->assertHeader('Idempotent-Replayed', 'true');

        // Exactly one deposit, exactly one credit.
        $this->assertSame(1, Transaction::count());
        $this->assertSame(5000, $this->balanceOf($user));
        // Replay returns the cached body verbatim.
        $this->assertSame($first->json('data.uuid'), $second->json('data.uuid'));
    }

    public function test_reusing_a_key_with_a_different_payload_is_rejected(): void
    {
        $user = $this->makeUser(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/deposit', ['amount_minor' => 5000], ['Idempotency-Key' => 'dep-2'])->assertCreated();

        $this->postJson('/api/wallet/deposit', ['amount_minor' => 6000], ['Idempotency-Key' => 'dep-2'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSE');

        $this->assertSame(5000, $this->balanceOf($user));
    }

    public function test_missing_key_is_rejected(): void
    {
        $user = $this->makeUser(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/wallet/deposit', ['amount_minor' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_in_flight_duplicate_is_conflicted_then_replays_once_completed(): void
    {
        $user = $this->makeUser(0);
        $service = app(IdempotencyService::class);

        // First claim wins and is in progress.
        $record = $service->claim($user->id, 'k', 'hash-abc');
        $this->assertSame(IdempotencyKey::STATUS_IN_PROGRESS, $record->status);

        // A concurrent duplicate (same payload hash) while in flight -> 409.
        $this->expectException(IdempotencyConflictException::class);
        $service->claim($user->id, 'k', 'hash-abc');
    }

    public function test_completed_key_replays_and_mismatch_is_reuse(): void
    {
        $user = $this->makeUser(0);
        $service = app(IdempotencyService::class);

        $record = $service->claim($user->id, 'k2', 'hash-xyz');
        $service->complete($record, 201, ['data' => ['ok' => true]], null);

        // Same key + same hash, now completed -> returns the completed record for replay.
        $replay = $service->claim($user->id, 'k2', 'hash-xyz');
        $this->assertSame(IdempotencyKey::STATUS_COMPLETED, $replay->status);
        $this->assertSame(201, $replay->response_code);

        // Same key + different hash -> reuse error.
        $this->expectException(IdempotencyKeyReuseException::class);
        $service->claim($user->id, 'k2', 'different-hash');
    }

    public function test_unique_constraint_enforces_one_row_per_user_and_key(): void
    {
        $user = $this->makeUser(0);

        IdempotencyKey::create([
            'user_id' => $user->id, 'key' => 'dup', 'request_hash' => 'h',
            'status' => IdempotencyKey::STATUS_IN_PROGRESS, 'locked_at' => now(), 'expires_at' => now()->addDay(),
        ]);

        $this->expectException(QueryException::class);
        IdempotencyKey::create([
            'user_id' => $user->id, 'key' => 'dup', 'request_hash' => 'h2',
            'status' => IdempotencyKey::STATUS_IN_PROGRESS, 'locked_at' => now(), 'expires_at' => now()->addDay(),
        ]);
    }
}
