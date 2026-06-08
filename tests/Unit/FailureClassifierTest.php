<?php

namespace Tests\Unit;

use App\Exceptions\InsufficientFundsException;
use App\Exceptions\TemporaryPaymentException;
use App\Services\FailureClassifier;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FailureClassifierTest extends TestCase
{
    private FailureClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new FailureClassifier();
    }

    public function test_temporary_payment_exception_is_temporary(): void
    {
        $this->assertTrue($this->classifier->isTemporary(new TemporaryPaymentException()));
    }

    public function test_insufficient_funds_is_permanent(): void
    {
        $this->assertFalse($this->classifier->isTemporary(new InsufficientFundsException()));
    }

    public function test_generic_exception_is_permanent(): void
    {
        $this->assertFalse($this->classifier->isTemporary(new RuntimeException('boom')));
    }

    public function test_database_deadlock_is_temporary(): void
    {
        $pdo = new PDOException('Deadlock found when trying to get lock');
        $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
        $queryException = new QueryException('mysql', 'update wallets ...', [], $pdo);

        $this->assertTrue($this->classifier->isTemporary($queryException));
    }
}
