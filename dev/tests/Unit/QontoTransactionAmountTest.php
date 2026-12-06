<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Amount readers of QontoTransaction: exact cents first, decimal amount as a fallback.
 */
final class QontoTransactionAmountTest extends TestCase
{
    public function testSignedAmountCentsOfADebitIsNegative(): void
    {
        $this->assertSame(-1250, QontoTransaction::signedAmountCents(['side' => 'debit', 'amount_cents' => 1250]));
    }

    public function testSignedAmountCentsOfACreditIsPositive(): void
    {
        $this->assertSame(1250, QontoTransaction::signedAmountCents(['side' => 'credit', 'amount_cents' => 1250]));
    }

    public function testAmountCentsIgnoresASignAlreadyPresent(): void
    {
        $this->assertSame(1250, QontoTransaction::amountCents(['side' => 'debit', 'amount_cents' => -1250]));
    }

    public function testAmountCentsFallsBackOnTheDecimalAmount(): void
    {
        $this->assertSame(1999, QontoTransaction::amountCents(['side' => 'credit', 'amount' => 19.99]));
    }

    public function testAmountCentsPrefersTheCentsField(): void
    {
        $this->assertSame(100, QontoTransaction::amountCents(['amount_cents' => 100, 'amount' => 5.0]));
    }

    public function testMissingOrMalformedAmountReadsAsZero(): void
    {
        $this->assertSame(0, QontoTransaction::amountCents([]));
        $this->assertSame(0, QontoTransaction::amountCents(['amount' => 'abc']));
        $this->assertSame(0.0, QontoTransaction::signedAmount([]));
    }

    public function testSignedAmountFollowsTheSide(): void
    {
        $this->assertSame(-12.5, QontoTransaction::signedAmount(['side' => 'debit', 'amount_cents' => 1250]));
        $this->assertSame(12.5, QontoTransaction::signedAmount(['side' => 'credit', 'amount_cents' => 1250]));
    }
}
