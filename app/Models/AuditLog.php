<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $actor_user_id
 * @property int|null $transaction_id
 * @property string $action
 * @property array|null $metadata
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null; // append-only; only created_at is tracked

    protected $fillable = [
        'actor_user_id',
        'transaction_id',
        'action',
        'metadata',
    ];

    protected $casts = [
        'metadata' => 'array',
    ];
}
