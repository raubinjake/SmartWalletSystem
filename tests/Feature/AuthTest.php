<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/** Requirement 1 (token auth) and 2 (a wallet per user). */
class AuthTest extends TestCase
{
    public function test_registration_creates_user_wallet_and_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token']);

        $user = User::where('email', 'alice@example.com')->firstOrFail();
        // A user can never exist without a wallet (created in the same transaction).
        $this->assertNotNull($user->wallet);
        $this->assertSame(0, (int) $user->wallet->balance_minor);
    }

    public function test_registration_rejects_duplicate_email(): void
    {
        $this->makeUser(email: 'dupe@example.com');

        $this->postJson('/api/register', [
            'name' => 'Bob', 'email' => 'dupe@example.com', 'password' => 'password123',
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_login_returns_token_with_correct_password(): void
    {
        User::factory()->create(['email' => 'carol@example.com', 'password' => 'password123']);

        $this->postJson('/api/login', ['email' => 'carol@example.com', 'password' => 'password123'])
            ->assertOk()
            ->assertJsonStructure(['token']);
    }

    public function test_login_rejects_wrong_password(): void
    {
        User::factory()->create(['email' => 'dan@example.com', 'password' => 'password123']);

        $this->postJson('/api/login', ['email' => 'dan@example.com', 'password' => 'wrong-password'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_protected_route_requires_token(): void
    {
        $this->getJson('/api/wallet')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }
}
