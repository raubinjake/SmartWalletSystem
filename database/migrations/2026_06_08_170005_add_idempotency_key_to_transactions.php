<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // Binds a money movement to its idempotency key at the SOURCE: one transaction per
            // (initiator, key). This makes the money move at-most-once independent of any middleware
            // bookkeeping, closing the stale-reclaim / crash-window double-spend holes. NULL is allowed
            // for non-idempotent internal callers (MySQL permits multiple NULLs in a UNIQUE index).
            $table->string('idempotency_key', 80)->nullable()->after('uuid');
            $table->unique(['initiator_user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['initiator_user_id', 'idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
