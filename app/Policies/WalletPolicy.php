<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;

class WalletPolicy
{
    /** A user may only ever see/operate their own wallet. */
    public function operate(User $user, Wallet $wallet): bool
    {
        return $wallet->user_id === $user->id;
    }

    /** A user may view a transaction only if they initiated it or are a participant wallet owner. */
    public function viewTransaction(User $user, Transaction $transaction): bool
    {
        if ($transaction->initiator_user_id === $user->id) {
            return true;
        }

        $walletId = $user->wallet?->id;

        return $walletId !== null
            && ($transaction->from_wallet_id === $walletId || $transaction->to_wallet_id === $walletId);
    }
}
