<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\IdempotencyKeyReuseException;
use App\Models\IdempotencyKey;
use Illuminate\Database\QueryException;

/**
 * Per-user idempotency, gated by the UNIQUE(user_id, key) DB constraint — never an application read.
 * The claim is an INSERT: whoever wins the insert owns the request; everyone else resolves the
 * existing row (replay if completed, 409 if still in flight, 422 on payload mismatch).
 */
class IdempotencyService
{
    private const STALE_AFTER_SECONDS = 90;
    private const TTL_HOURS = 24;

    /**
     * Attempt to claim the key. Returns the record to operate on. If the returned record's status is
     * `completed`, the caller must replay its cached response instead of running the operation.
     *
     * @throws IdempotencyKeyReuseException|IdempotencyConflictException
     */
    public function claim(int $userId, string $key, string $requestHash): IdempotencyKey
    {
        try {
            // The gate: a fresh in_progress claim. A duplicate key throws a unique violation.
            return IdempotencyKey::create([
                'user_id' => $userId,
                'key' => $key,
                'request_hash' => $requestHash,
                'status' => IdempotencyKey::STATUS_IN_PROGRESS,
                'locked_at' => now(),
                'expires_at' => now()->addHours(self::TTL_HOURS),
            ]);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            return $this->resolveExisting($userId, $key, $requestHash);
        }
    }

    public function complete(IdempotencyKey $record, int $statusCode, array $body, ?int $transactionId = null): void
    {
        $record->forceFill([
            'status' => IdempotencyKey::STATUS_COMPLETED,
            'response_code' => $statusCode,
            'response_body' => $body,
            'transaction_id' => $transactionId,
        ])->save();
    }

    /** Release a claim so a genuine retry can proceed (used when the operation errored server-side). */
    public function release(IdempotencyKey $record): void
    {
        $record->delete();
    }

    private function resolveExisting(int $userId, string $key, string $requestHash): IdempotencyKey
    {
        $record = IdempotencyKey::where('user_id', $userId)->where('key', $key)->firstOrFail();

        if ($record->request_hash !== $requestHash) {
            throw new IdempotencyKeyReuseException();
        }

        if ($record->status === IdempotencyKey::STATUS_COMPLETED) {
            return $record; // caller replays the cached response
        }

        // Still in progress: reclaim if the previous holder appears to have crashed, else reject.
        if ($record->locked_at && $record->locked_at->lt(now()->subSeconds(self::STALE_AFTER_SECONDS))) {
            $record->forceFill(['locked_at' => now()])->save();

            return $record;
        }

        throw new IdempotencyConflictException();
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062 || (string) $e->getCode() === '23000';
    }
}
