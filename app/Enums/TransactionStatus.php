<?php

namespace App\Enums;

enum TransactionStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case RetryScheduled = 'retry_scheduled';
    case Failed = 'failed';

    /** Terminal states: money has either been applied once (completed) or will never be (failed). */
    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Failed;
    }
}
