<?php

namespace App\Http\Controllers;

use App\Http\Requests\DepositRequest;
use App\Http\Requests\WithdrawRequest;
use App\Http\Resources\TransactionResource;
use App\Http\Resources\WalletResource;
use App\Models\Transaction;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class WalletController extends Controller
{
    public function __construct(private readonly WalletService $wallets) {}

    public function show(Request $request): WalletResource
    {
        $wallet = $request->user()->wallet;
        Gate::authorize('operate', $wallet); // belt-and-suspenders; wallet is already the caller's

        return new WalletResource($wallet);
    }

    public function transactions(Request $request): AnonymousResourceCollection
    {
        $walletId = $request->user()->wallet->id;

        $transactions = Transaction::query()
            ->where(fn ($q) => $q->where('from_wallet_id', $walletId)->orWhere('to_wallet_id', $walletId))
            ->latest('id')
            ->paginate(20);

        return TransactionResource::collection($transactions);
    }

    public function deposit(DepositRequest $request): JsonResponse
    {
        Gate::authorize('operate', $request->user()->wallet);

        $tx = $this->wallets->deposit($request->user(), (int) $request->integer('amount_minor'), $request->header('Idempotency-Key'));

        return (new TransactionResource($tx))->response()->setStatusCode(201);
    }

    public function withdraw(WithdrawRequest $request): JsonResponse
    {
        Gate::authorize('operate', $request->user()->wallet);

        $tx = $this->wallets->withdraw($request->user(), (int) $request->integer('amount_minor'), $request->header('Idempotency-Key'));

        return (new TransactionResource($tx))->response()->setStatusCode(201);
    }
}
