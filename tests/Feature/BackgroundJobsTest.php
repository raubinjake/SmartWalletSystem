<?php

namespace Tests\Feature;

use App\Jobs\RecordAuditLogJob;
use App\Jobs\SendTransferNotificationJob;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Requirement 10: after a transfer, record an audit entry and notify via a background job. */
class BackgroundJobsTest extends TestCase
{
    private function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    public function test_transfer_dispatches_audit_and_notification_jobs_after_commit(): void
    {
        Queue::fake();
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        Sanctum::actingAs($alice);

        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 2000], $this->key())
            ->assertCreated();

        Queue::assertPushed(RecordAuditLogJob::class);
        Queue::assertPushed(SendTransferNotificationJob::class);
    }

    public function test_transfer_records_audit_and_notifies_both_participants(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        Sanctum::actingAs($alice);

        // Sync queue + afterCommit means the jobs have actually run by the time the response returns.
        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 2000], $this->key())
            ->assertCreated();

        $this->assertDatabaseHas('audit_logs', ['action' => 'transfer.completed']);
        $this->assertSame(2, DB::table('notifications')->count()); // sender + recipient
    }

    public function test_audit_entry_is_not_duplicated_when_the_job_reruns(): void
    {
        $alice = $this->makeUser(10000);
        $bob = $this->makeUser(0);
        $tx = app(WalletService::class)->transfer($alice, $bob->id, 1000, false);

        // Re-dispatch the same audit action twice more — the UNIQUE(transaction_id, action) gate holds.
        RecordAuditLogJob::dispatchSync($tx->id, 'transfer.completed', ['x' => 1]);
        RecordAuditLogJob::dispatchSync($tx->id, 'transfer.completed', ['x' => 2]);

        $this->assertSame(1, DB::table('audit_logs')
            ->where('transaction_id', $tx->id)->where('action', 'transfer.completed')->count());
    }

    public function test_no_success_audit_or_notification_when_the_transfer_fails(): void
    {
        $alice = $this->makeUser(500);
        $bob = $this->makeUser(0);
        Sanctum::actingAs($alice);

        $this->postJson('/api/transfers', ['to_user_id' => $bob->id, 'amount_minor' => 5000], $this->key())
            ->assertStatus(422);

        $this->assertDatabaseMissing('audit_logs', ['action' => 'transfer.completed']);
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame(500, $this->balanceOf($alice));
    }
}
