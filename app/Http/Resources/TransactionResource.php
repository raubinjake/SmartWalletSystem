<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Transaction */
class TransactionResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        // A counterparty's resulting balance is private: only expose the balance-after for the wallet
        // the viewer actually owns.
        $viewerWalletId = $request->user()?->wallet?->id;

        return [
            'uuid' => $this->uuid,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'amount_minor' => (int) $this->amount_minor,
            'currency' => $this->currency,
            'from_wallet_id' => $this->from_wallet_id,
            'to_wallet_id' => $this->to_wallet_id,
            'from_balance_after_minor' => $this->from_wallet_id === $viewerWalletId ? $this->from_balance_after_minor : null,
            'to_balance_after_minor' => $this->to_wallet_id === $viewerWalletId ? $this->to_balance_after_minor : null,
            'auto_retry' => (bool) $this->auto_retry,
            'attempts' => (int) $this->attempts,
            'last_error_code' => $this->last_error_code,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
