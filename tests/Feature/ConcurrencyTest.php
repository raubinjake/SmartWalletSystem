<?php

namespace Tests\Feature;

use App\Models\User;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Requirement 5 (the headline): concurrent requests can never spend the same money twice.
 *
 * These tests spawn real OS processes that each boot the framework independently and race against
 * the SAME MySQL InnoDB database, genuinely exercising SELECT ... FOR UPDATE. (On SQLite, lockForUpdate
 * is a no-op and these would falsely pass — hence the suite runs on MySQL.)
 */
class ConcurrencyTest extends TestCase
{
    private function transferProcess(User $from, User $to, int $amount, float $startAt): Process
    {
        return new Process(
            [PHP_BINARY, base_path('tests/scripts/transfer_once.php'), (string) $from->id, (string) $to->id, (string) $amount, (string) $startAt],
            base_path(),
            ['DB_DATABASE' => 'smart_wallet_test'],
        );
    }

    /** @param Process[] $processes */
    private function runAll(array $processes): string
    {
        foreach ($processes as $p) {
            $p->start();
        }
        $output = '';
        foreach ($processes as $p) {
            $p->wait();
            $output .= $p->getOutput().$p->getErrorOutput();
        }

        return $output;
    }

    public function test_two_parallel_transfers_cannot_double_spend(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);

        $startAt = microtime(true) + 1.0; // shared barrier to maximise the race
        $output = $this->runAll([
            $this->transferProcess($alice, $bob, 10000, $startAt),
            $this->transferProcess($alice, $bob, 10000, $startAt),
        ]);

        // Exactly one wins; the other is rejected for insufficient funds.
        $this->assertSame(1, substr_count($output, 'OK completed'), "Output was:\n$output");
        $this->assertSame(1, substr_count($output, 'ERR INSUFFICIENT_FUNDS'), "Output was:\n$output");

        // The money moved exactly once and the balance never went negative.
        $this->assertSame(0, $this->balanceOf($alice));
        $this->assertSame(10000, $this->balanceOf($bob));
        $this->assertGreaterThanOrEqual(0, $this->balanceOf($alice));
    }

    public function test_opposing_transfers_do_not_deadlock(): void
    {
        $a = $this->makeUser(100000);
        $b = $this->makeUser(100000);

        $startAt = microtime(true) + 1.0;
        $processes = [];
        for ($i = 0; $i < 5; $i++) {
            $processes[] = $this->transferProcess($a, $b, 1000, $startAt); // A -> B
            $processes[] = $this->transferProcess($b, $a, 1000, $startAt); // B -> A
        }

        $output = $this->runAll($processes);

        // Ascending-id lock ordering means no deadlock cycle: every transfer completes.
        $this->assertSame(10, substr_count($output, 'OK completed'), "Output was:\n$output");
        $this->assertSame(0, substr_count($output, 'ERR'), "Output was:\n$output");

        // 5 each way nets to zero change.
        $this->assertSame(100000, $this->balanceOf($a));
        $this->assertSame(100000, $this->balanceOf($b));
    }
}
