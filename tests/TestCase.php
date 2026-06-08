<?php

namespace Tests;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // Truncation (not a wrapping transaction) so real COMMITs happen: required for FOR UPDATE
    // concurrency tests and for DB::afterCommit() queued jobs to fire.
    use DatabaseTruncation;

    /** Create a user with a wallet seeded to the given balance (minor units). */
    protected function makeUser(int $balanceMinor = 0, ?string $email = null): User
    {
        $user = User::factory()->create($email ? ['email' => $email] : []);
        Wallet::create(['user_id' => $user->id, 'currency' => 'INR', 'balance_minor' => $balanceMinor]);

        return $user->refresh();
    }

    protected function balanceOf(User $user): int
    {
        return (int) $user->wallet()->first()->balance_minor;
    }
}
