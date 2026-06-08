<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Records an audit entry off the request path. Idempotent via the UNIQUE(transaction_id, action)
 * constraint, so a queue retry never duplicates the entry.
 */
class RecordAuditLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int,int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $transactionId,
        public string $action,
        public array $metadata = [],
    ) {}

    public function handle(): void
    {
        $tx = Transaction::find($this->transactionId);

        AuditLog::firstOrCreate(
            ['transaction_id' => $this->transactionId, 'action' => $this->action],
            ['actor_user_id' => $tx?->initiator_user_id, 'metadata' => $this->metadata],
        );
    }
}
