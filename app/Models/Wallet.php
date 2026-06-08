<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's wallet. `balance_minor` (signed BIGINT minor units) is the authoritative balance and is
 * mutated only inside the locked transaction in WalletService::applyMovement().
 *
 * @property int $id
 * @property int $user_id
 * @property string $currency
 * @property int $balance_minor
 * @property int $version
 */
class Wallet extends Model
{
    protected $fillable = [
        'user_id',
        'currency',
        'balance_minor',
        'version',
    ];

    protected $casts = [
        'balance_minor' => 'integer',
        'version' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
