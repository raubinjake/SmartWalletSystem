<?php

/**
 * Standalone transfer runner for the real-concurrency test. Each invocation boots the framework in
 * its OWN process and performs exactly one transfer through WalletService, so two of these racing
 * against the same MySQL genuinely exercise SELECT ... FOR UPDATE.
 *
 * Usage: DB_DATABASE=smart_wallet_test php transfer_once.php <fromUserId> <toUserId> <amountMinor> <startAtEpochFloat>
 * Prints one line: "OK <status>" or "ERR <CODE>".
 */

use App\Models\User;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Force the connection onto the test database deterministically (independent of .env load order).
if ($db = getenv('DB_DATABASE')) {
    config(['database.connections.mysql.database' => $db]);
    DB::purge('mysql');
}

$fromId = (int) ($argv[1] ?? 0);
$toId = (int) ($argv[2] ?? 0);
$amount = (int) ($argv[3] ?? 0);
$startAt = (float) ($argv[4] ?? 0);

$user = User::find($fromId);

// Barrier: all racers wake at the same instant to maximise overlap on the lock.
if ($startAt > 0) {
    $wait = $startAt - microtime(true);
    if ($wait > 0) {
        usleep((int) ($wait * 1_000_000));
    }
}

try {
    $tx = app(WalletService::class)->transfer($user, $toId, $amount, false);
    fwrite(STDOUT, 'OK '.$tx->status->value."\n");
} catch (Throwable $e) {
    $code = method_exists($e, 'errorCode') ? $e->errorCode() : class_basename($e);
    fwrite(STDOUT, 'ERR '.$code."\n");
}
