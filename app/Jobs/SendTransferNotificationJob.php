<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\Transaction;
use App\Notifications\TransferStatusNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Notifies the participants of a transfer off the request path. Idempotent per (transaction, status):
 * it claims a UNIQUE audit marker first and only sends if it won the claim, so a queue retry — or two
 * jobs racing — sends the notification exactly once per terminal state.
 */
class SendTransferNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int,int> */
    public array $backoff = [10, 30, 60];

    public function __construct(public int $transactionId) {}

    public function handle(): void
    {
        $tx = Transaction::with(['initiator', 'fromWallet.user', 'toWallet.user'])->find($this->transactionId);
        if (! $tx) {
            return;
        }

        // Idempotency gate: a unique marker keyed by the terminal status we are notifying about.
        $marker = AuditLog::firstOrCreate(
            ['transaction_id' => $tx->id, 'action' => 'notified.'.$tx->status->value],
            ['actor_user_id' => $tx->initiator_user_id],
        );
        if (! $marker->wasRecentlyCreated) {
            return; // already notified for this state
        }

        $recipients = $this->recipients($tx);
        foreach ($recipients as $user) {
            $user->notify(new TransferStatusNotification($tx));
        }
    }

    private function recipients(Transaction $tx): Collection
    {
        $users = collect();

        if ($tx->fromWallet?->user) {
            $users->push($tx->fromWallet->user);
        }
        if ($tx->toWallet?->user) {
            $users->push($tx->toWallet->user);
        }
        if ($users->isEmpty() && $tx->initiator) {
            $users->push($tx->initiator);
        }

        return $users->unique('id')->values();
    }
}
