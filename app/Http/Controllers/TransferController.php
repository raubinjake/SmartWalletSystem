<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Http\Requests\TransferRequest;
use App\Http\Resources\TransactionResource;
use App\Models\Transaction;
use App\Policies\WalletPolicy;
use App\Services\WalletService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransferController extends Controller
{
    public function __construct(private readonly WalletService $wallets) {}

    public function store(TransferRequest $request): JsonResponse
    {
        $tx = $this->wallets->transfer(
            $request->user(),
            (int) $request->integer('to_user_id'),
            (int) $request->integer('amount_minor'),
            $request->autoRetry(),
            $request->header('Idempotency-Key'),
        );

        // A transfer queued for auto-retry is "accepted" (202); a completed one is "created" (201).
        $status = $tx->status === TransactionStatus::RetryScheduled ? 202 : 201;

        return (new TransactionResource($tx))->response()->setStatusCode($status);
    }

    public function show(Request $request, string $uuid): TransactionResource
    {
        $tx = Transaction::where('uuid', $uuid)->first();
        if (! $tx) {
            throw new ModelNotFoundException();
        }

        if (! (new WalletPolicy())->viewTransaction($request->user(), $tx)) {
            throw new AuthorizationException();
        }

        return new TransactionResource($tx);
    }
}
