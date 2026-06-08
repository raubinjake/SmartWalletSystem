<?php

namespace App\Services;

use App\Exceptions\DomainException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Decides whether a failure is *temporary* (eligible for auto-retry) or *permanent* (never retried).
 * Permanent: insufficient funds, validation, invalid recipient — anything the user must fix.
 * Temporary: explicit TemporaryPaymentException, DB deadlocks (40001/1213) and lock-wait timeouts (1205).
 */
class FailureClassifier
{
    public function isTemporary(Throwable $e): bool
    {
        if ($e instanceof DomainException) {
            return $e->isRetryable();
        }

        if ($e instanceof QueryException) {
            $sqlState = (string) $e->getCode();
            $driverCode = $e->errorInfo[1] ?? null;

            return $sqlState === '40001'                 // deadlock (SQLSTATE)
                || in_array($driverCode, [1213, 1205], true); // deadlock / lock wait timeout (MySQL)
        }

        return false; // default: permanent
    }

    public function codeFor(Throwable $e): string
    {
        if ($e instanceof DomainException) {
            return $e->errorCode();
        }

        if ($e instanceof QueryException && $this->isTemporary($e)) {
            return 'DB_CONTENTION';
        }

        return class_basename($e);
    }
}
