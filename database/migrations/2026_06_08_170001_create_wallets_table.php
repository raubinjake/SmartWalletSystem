<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('currency', 3)->default('INR');
            // Signed BIGINT minor units (paise/cents). System of record for the balance.
            $table->bigInteger('balance_minor')->default(0);
            // Optimistic-concurrency version, bumped on every write (defense in depth).
            $table->unsignedBigInteger('version')->default(0);
            $table->timestamps();
        });

        // Hard DB backstop: a user wallet can never go negative, even if app logic is bypassed.
        DB::statement('ALTER TABLE wallets ADD CONSTRAINT chk_wallets_balance_nonneg CHECK (balance_minor >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
