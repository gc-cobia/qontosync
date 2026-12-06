<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure static helpers of QontoUpdater: sign of a document type and exact comparison of the imputed total.
 */
final class QontoUpdaterTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function signs(): array
    {
        return [
            'customer invoice' => ['cinv', 1],
            'supplier invoice' => ['sinv', -1],
            'bank line'        => ['bank', 1],
            'vat'              => ['vat', -1],
            'social'           => ['social', -1],
            'salary'           => ['salary', -1],
            'expense report'   => ['expense', -1],
            'unknown'          => ['nope', 0],
        ];
    }

    #[DataProvider('signs')]
    public function testDocSign(string $type, int $expected): void
    {
        $this->assertSame($expected, QontoUpdater::docSign($type));
    }

    /** @return array<string, array{string, array<int|string, float|int|string>, array<string, mixed>, bool}> */
    public static function imputations(): array
    {
        $credit = static fn(int $cents): array => ['side' => 'credit', 'amount_cents' => $cents];
        $debit  = static fn(int $cents): array => ['side' => 'debit', 'amount_cents' => $cents];

        return [
            'customer invoice, exact credit'      => ['cinv', [1 => 100.00], $credit(10000), true],
            'customer invoice, one cent short'    => ['cinv', [1 => 99.99], $credit(10000), false],
            'customer invoice, one cent over'     => ['cinv', [1 => 100.01], $credit(10000), false],
            'supplier invoice, exact debit'       => ['sinv', [1 => 12.50], $debit(1250), true],
            'supplier invoice paid by a credit'   => ['sinv', [1 => 12.50], $credit(1250), false],
            'customer invoice paid by a debit'    => ['cinv', [1 => 12.50], $debit(1250), false],
            'float sum 0.1 + 0.2 equals 0.30'     => ['cinv', [1 => 0.1, 2 => 0.2], $credit(30), true],
            'several invoices add up'             => ['cinv', [1 => 60.00, 2 => 40.00], $credit(10000), true],
            'invoice and credit note'             => ['cinv', [1 => 100.00, 2 => -30.00], $credit(7000), true],
            'amounts as strings'                  => ['cinv', [1 => '19.90', 2 => '0.10'], $credit(2000), true],
            'amounts rounded to the cent'         => ['cinv', [1 => 10.004], $credit(1000), true],
            'unknown type never matches'          => ['nope', [1 => 10.00], $credit(1000), false],
            'no amount never matches a credit'    => ['cinv', [], $credit(1000), false],
            'amount from a decimal field'         => ['cinv', [1 => 12.34], ['side' => 'credit', 'amount' => 12.34], true],
        ];
    }

    /**
     * @param array<int|string, float|int|string> $amounts
     * @param array<string, mixed>                $trx
     */
    #[DataProvider('imputations')]
    public function testImputationMatches(string $type, array $amounts, array $trx, bool $expected): void
    {
        $this->assertSame($expected, QontoUpdater::imputationMatches($type, $amounts, $trx));
    }
}
