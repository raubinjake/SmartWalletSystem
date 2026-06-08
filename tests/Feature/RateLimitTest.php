<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Requirement 8: basic protection against too many requests in a short time. */
class RateLimitTest extends TestCase
{
    public function test_money_endpoints_are_rate_limited_per_user(): void
    {
        $user = $this->makeUser(0);
        Sanctum::actingAs($user);

        // 20/min allowed.
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/wallet/deposit', ['amount_minor' => 1], ['Idempotency-Key' => (string) Str::uuid()])
                ->assertCreated();
        }

        // 21st is throttled.
        $this->postJson('/api/wallet/deposit', ['amount_minor' => 1], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED')
            ->assertHeader('Retry-After');
    }

    public function test_login_is_rate_limited_per_ip_and_email(): void
    {
        User::factory()->create(['email' => 'rl@example.com', 'password' => 'password123']);

        // 5/min allowed (these fail auth but still count).
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'rl@example.com', 'password' => 'wrong'])
                ->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => 'rl@example.com', 'password' => 'wrong'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED');
    }
}
