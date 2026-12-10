<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::imputationMatches(): whether the amounts imputed on documents add up exactly to the Qonto amount,
 * compared in integer cents.
 */
final class imputationMatchesTest extends TestCase
{
    /** Qonto transaction: unsigned amount, the direction is in `side`. */
    private static function trx(string $side, float|string $amount): array
    {
        return ['side' => $side, 'amount' => $amount];
    }

    public function testCustomerInvoiceMatchesACreditOfTheSameAmount(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 100.00], self::trx('credit', 100.0)));
    }

    public function testSupplierInvoiceMatchesADebitOfTheSameAmount(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 100.00], self::trx('debit', 100.0)));
    }

    public function testBankLineMatchesLikeACustomerInvoice(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('bank', [1 => 40.0], self::trx('credit', 40.0)));
        $this->assertFalse(QontoUpdater::imputationMatches('bank', [1 => 40.0], self::trx('debit', 40.0)));
    }

    public function testCustomerInvoiceDoesNotMatchADebit(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 100.0], self::trx('debit', 100.0)));
    }

    public function testSupplierInvoiceDoesNotMatchACredit(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('sinv', [1 => 100.0], self::trx('credit', 100.0)));
    }

    public function testAmountsOfSeveralDocumentsAreAddedUp(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 60.0, 2 => 40.0], self::trx('credit', 100.0)));
    }

    public function testCreditNoteIsSubtractedFromTheTotal(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 100.0, 2 => -50.0], self::trx('debit', 50.0)));
    }

    public function testTotalLowerThanTheTransactionDoesNotMatch(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 99.99], self::trx('credit', 100.0)));
    }

    public function testTotalHigherThanTheTransactionDoesNotMatch(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 100.01], self::trx('credit', 100.0)));
    }

    public function testFloatSumErrorDoesNotMakeEqualTotalsDiffer(): void
    {
        // 0.1 + 0.2 is 0.30000000000000004 in float
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 0.1, 2 => 0.2], self::trx('credit', 0.3)));
    }

    public function testAmountIsRoundedToTheCentBeforeBeingConvertedToCents(): void
    {
        // 1.005 * 100 is 100.49999999999999 in float, so only the rounding to 2 decimals first gives 101 cents
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 1.005], self::trx('credit', 1.01)));
    }

    public function testAmountsGivenAsStringsAreAccepted(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => '12.50'], self::trx('credit', 12.5)));
    }

    public function testQontoAmountInCentsIsUsedWhenPresent(): void
    {
        $trx = ['side' => 'debit', 'amount_cents' => 1250, 'amount' => 12.5];

        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 12.5], $trx));
    }

    public function testQontoAmountIsReadFromAmountWithoutCents(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 19.99], self::trx('debit', '19.99')));
    }

    /** @return array<string, array{string}> */
    public static function signedOutTypeProvider(): array
    {
        return [['sinv'], ['vat'], ['social'], ['salary'], ['expense']];
    }

    #[DataProvider('signedOutTypeProvider')]
    public function testOutgoingTypesMatchADebitOnly(string $type): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches($type, [1 => 25.0], self::trx('debit', 25.0)));
        $this->assertFalse(QontoUpdater::imputationMatches($type, [1 => 25.0], self::trx('credit', 25.0)));
    }

    public function testUnknownTypeDoesNotMatchANonZeroTransaction(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('proposal', [1 => 100.0], self::trx('credit', 100.0)));
    }

    public function testUnknownTypeDoesNotMatchAZeroTransaction(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('proposal', [], self::trx('credit', 0.0)));
        $this->assertFalse(QontoUpdater::imputationMatches('proposal', [1 => 0.0], self::trx('credit', 0.0)));
    }

    public function testNoAmountDoesNotMatchANonZeroTransaction(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [], self::trx('credit', 100.0)));
    }

    public function testNoAmountMatchesAZeroTransaction(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [], self::trx('credit', 0.0)));
    }

    public function testCreditNoteAloneMatchesTheRefundOnACustomerInvoice(): void
    {
        // A credit note (negative amount) is refunded by a debit
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => -50.0], self::trx('debit', 50.0)));
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => -50.0], self::trx('credit', 50.0)));
    }

    public function testAmountInCentsTakesPrecedenceOverTheAmount(): void
    {
        $trx = ['side' => 'credit', 'amount_cents' => 1250, 'amount' => 99.0];

        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 12.5], $trx));
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 99.0], $trx));
    }

    public function testTransactionWithoutSideIsACredit(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 10.0], ['amount' => 10.0]));
        $this->assertFalse(QontoUpdater::imputationMatches('sinv', [1 => 10.0], ['amount' => 10.0]));
    }

    public function testTransactionWithoutAmountIsZero(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 0.0], ['side' => 'credit']));
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 10.0], ['side' => 'credit']));
    }

    public function testNonNumericAmountCountsAsZero(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 10.0, 2 => 'abc'], self::trx('credit', 10.0)));
    }

    public function testNegativeAmountIsRoundedToTheCentBeforeBeingConvertedToCents(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => -1.005], self::trx('debit', 1.01)));
    }

    /** @return array<string, array{float|string|null, float}> Imputed amount, Qonto credit amount that it matches */
    public static function matchingBoundaryProvider(): array
    {
        return [
            'below half a cent rounds down'      => [0.004, 0.0],
            'half a cent rounds up'              => [0.005, 0.01],
            'above half a cent rounds up'        => [0.006, 0.01],
            'one cent'                           => [0.01, 0.01],
            'zero'                               => [0.0, 0.0],
            'negative zero'                      => [-0.0, 0.0],
            'large amount'                       => [999999999.99, 999999999.99],
            'scientific notation string'         => ['1e2', 100.0],
            'empty string counts as zero'        => ['', 0.0],
            'null counts as zero'                => [null, 0.0],
        ];
    }

    #[DataProvider('matchingBoundaryProvider')]
    public function testBoundaryAmountsMatch(float|string|null $imputed, float $qonto): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => $imputed], self::trx('credit', $qonto)));
    }

    public function testOneCentLessOnALargeAmountDoesNotMatch(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 999999999.98], self::trx('credit', 999999999.99)));
    }

    public function testDecimalCommaIsNotUnderstood(): void
    {
        // (float) '12,50' is 12
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => '12,50'], self::trx('credit', 12.5)));
    }

    public function testZeroImputedOnAZeroDebitMatches(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 0.0], self::trx('debit', 0.0)));
    }

    public function testManyDocumentsAreAddedUpWithoutDrift(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', array_fill(1, 1000, 0.01), self::trx('credit', 10.0)));
    }

    public function testDocumentKeysAreNotUsed(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', ['a' => 10.0], self::trx('credit', 10.0)));
    }

    public function testSideOfTheTransactionDecidesTheDirectionNotTheSignOfItsAmount(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('sinv', [1 => 12.5], self::trx('debit', -12.5)));
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 12.5], self::trx('credit', -12.5)));
    }

    public function testSideIsCaseSensitive(): void
    {
        // 'DEBIT' is not 'debit': the transaction is read as a credit
        $this->assertFalse(QontoUpdater::imputationMatches('sinv', [1 => 12.5], self::trx('DEBIT', 12.5)));
    }

    public function testAmountInCentsIsAcceptedAsAStringAndWithoutItsSign(): void
    {
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 12.5], ['side' => 'credit', 'amount_cents' => '1250']));
        $this->assertTrue(QontoUpdater::imputationMatches('cinv', [1 => 12.5], ['side' => 'credit', 'amount_cents' => -1250]));
    }

    public function testZeroAmountInCentsIsUsedEvenIfTheAmountIsNot(): void
    {
        $this->assertFalse(QontoUpdater::imputationMatches('cinv', [1 => 5.0], ['side' => 'credit', 'amount_cents' => 0, 'amount' => 5.0]));
    }

    public function testEveryAmountFromOneCentToOneHundredEurosMatchesItsOwnCents(): void
    {
        // Float products such as 0.07 * 100 (7.000000000000001) must not lose or gain a cent
        for ($cents = 1; $cents <= 10000; $cents++) {
            $amount = $cents / 100;

            $this->assertTrue(
                QontoUpdater::imputationMatches('cinv', [1 => $amount], ['side' => 'credit', 'amount_cents' => $cents]),
                'credit of ' . $cents . ' cents'
            );
            $this->assertTrue(
                QontoUpdater::imputationMatches('sinv', [1 => $amount], ['side' => 'debit', 'amount_cents' => $cents]),
                'debit of ' . $cents . ' cents'
            );
        }
    }
}
