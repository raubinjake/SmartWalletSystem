<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->enum('type', ['deposit', 'withdraw', 'transfer']);
            $table->enum('status', ['pending', 'processing', 'completed', 'retry_scheduled', 'failed'])
                ->default('pending');
            $table->foreignId('initiator_user_id')->constrained('users');
            $table->unsignedBigInteger('from_wallet_id')->nullable(); // null for deposit
            $table->unsignedBigInteger('to_wallet_id')->nullable();   // null for withdraw
            $table->bigInteger('amount_minor');
            $table->char('currency', 3)->default('INR');
            // Optional snapshots for the history endpoint (no double-entry ledger in scope).
            $table->bigInteger('from_balance_after_minor')->nullable();
            $table->bigInteger('to_balance_after_minor')->nullable();
            $table->boolean('auto_retry')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->timestamp('next_retry_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->foreign('from_wallet_id')->references('id')->on('wallets');
            $table->foreign('to_wallet_id')->references('id')->on('wallets');
            $table->index(['status', 'next_retry_at']);   // scheduler scan for due retries
            $table->index(['from_wallet_id', 'id']);       // history queries
            $table->index(['to_wallet_id', 'id']);
        });

        DB::statement('ALTER TABLE transactions ADD CONSTRAINT chk_tx_amount_positive CHECK (amount_minor > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
