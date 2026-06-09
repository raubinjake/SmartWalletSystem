<?php

namespace App\Console\Commands;

use App\Enums\TransactionStatus;
use App\Jobs\RetryPaymentJob;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Scheduler entry point (runs every minute). Dispatches a retry job for each payment whose backoff
 * window has elapsed. `skipLocked` inside the selection transaction means overlapping scheduler ticks
 * never grab the same row; the per-row status guard in RetryPaymentJob is the real safety net.
 */
class ProcessPaymentRetries extends Command
{
    protected $signature = 'payments:process-retries';

    protected $description = 'Dispatch auto-retry jobs for payments whose retry window has elapsed';

    /** A row claimed for retry but left in 'processing' this long is assumed to have crashed mid-retry. */
    private const STUCK_PROCESSING_MINUTES = 5;

    public function handle(): int
    {
        // Reaper: recover retries whose worker crashed AFTER claiming the row (stuck in 'processing').
        // applyMovement commits balance+status together, so a crash rolled the money back cleanly — this
        // only rescues the stuck state, never moves money. attempts already counted the crashed attempt.
        $reaped = Transaction::where('status', TransactionStatus::Processing->value)
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_PROCESSING_MINUTES))
            ->update([
                'status' => TransactionStatus::RetryScheduled->value,
                'next_retry_at' => now(),
                'updated_at' => now(),
            ]);

        if ($reaped > 0) {
            $this->info("Recovered {$reaped} stuck payment(s) from 'processing'.");
        }

        $dispatched = 0;

        DB::transaction(function () use (&$dispatched) {
            $lockMode = 'for update';
            try {
                $version = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
                if (version_compare($version, '8.0.0', '>=')) {
                    $lockMode = 'for update skip locked';
                }
            } catch (\Throwable $e) {
                // Keep the default 'for update' if version check fails
            }

            $due = Transaction::query()
                ->where('status', TransactionStatus::RetryScheduled)
                ->where('next_retry_at', '<=', now())
                ->orderBy('next_retry_at')
                ->limit(100)
                // FOR UPDATE SKIP LOCKED: overlapping scheduler ticks skip rows another tick already holds.
                ->lock($lockMode)
                ->get();

            foreach ($due as $tx) {
                RetryPaymentJob::dispatch($tx->id)->afterCommit();
                $dispatched++;
            }
        });

        $this->info("Dispatched {$dispatched} payment retry job(s).");

        return self::SUCCESS;
    }
}
