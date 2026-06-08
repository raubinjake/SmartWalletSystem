<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $key
 * @property string $request_hash
 * @property int|null $transaction_id
 * @property int|null $response_code
 * @property array|null $response_body
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $locked_at
 * @property \Illuminate\Support\Carbon $expires_at
 */
class IdempotencyKey extends Model
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'user_id',
        'key',
        'request_hash',
        'transaction_id',
        'response_code',
        'response_body',
        'status',
        'locked_at',
        'expires_at',
    ];

    protected $casts = [
        'response_body' => 'array',
        'response_code' => 'integer',
        'locked_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
