<?php

namespace App\Models;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per money event (deposit/withdraw/transfer) and the payment state machine.
 * `status` is the at-most-once guard for money application (see WalletService::applyMovement()).
 *
 * @property int $id
 * @property string $uuid
 * @property TransactionType $type
 * @property TransactionStatus $status
 * @property int $initiator_user_id
 * @property int|null $from_wallet_id
 * @property int|null $to_wallet_id
 * @property int $amount_minor
 * @property string $currency
 * @property bool $auto_retry
 * @property int $attempts
 * @property int $max_attempts
 */
class Transaction extends Model
{
    use HasUuids;

    protected $fillable = [
        'uuid',
        'idempotency_key',
        'type',
        'status',
        'initiator_user_id',
        'from_wallet_id',
        'to_wallet_id',
        'amount_minor',
        'currency',
        'from_balance_after_minor',
        'to_balance_after_minor',
        'auto_retry',
        'attempts',
        'max_attempts',
        'next_retry_at',
        'last_error_code',
        'failure_reason',
        'completed_at',
        'failed_at',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'status' => TransactionStatus::class,
        'amount_minor' => 'integer',
        'from_balance_after_minor' => 'integer',
        'to_balance_after_minor' => 'integer',
        'auto_retry' => 'boolean',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'next_retry_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    /** Only `uuid` is a generated UUID; the primary key stays auto-increment. */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function newUniqueId(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiator_user_id');
    }

    public function fromWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'from_wallet_id');
    }

    public function toWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'to_wallet_id');
    }
}
