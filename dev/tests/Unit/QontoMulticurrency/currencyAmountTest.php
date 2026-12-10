<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The class loads it with dol_include_once() when it is missing, which does not exist here
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontomulticurrency.class.php';

/**
 * QontoMulticurrency::currencyAmount(): amount in the local currency of a Qonto transaction imputed on an invoice,
 * imputed amount / amount of the transaction * local amount of the transaction, rounded to the cent.
 */
final class currencyAmountTest extends TestCase
{
	/** Qonto transaction: amount in the account currency (EUR) and in the local currency */
	private static function trx(float $amount, float $local_amount, string $side = 'debit'): array
	{
		return ['side' => $side, 'amount' => $amount, 'local_amount' => $local_amount, 'local_currency' => 'USD'];
	}

	public function testWholeTransactionGetsTheWholeLocalAmount(): void
	{
		$this->assertSame(11.49, QontoMulticurrency::currencyAmount(10.64, self::trx(10.64, 11.49)));
	}

	/** @return array<string, array{float, float}> Imputed amount of a transaction of 9.00 EUR = 9.99 USD, expected amount in USD */
	public static function shareProvider(): array
	{
		return [
			'a third'     => [3.00, 3.33],
			'two thirds'  => [6.00, 6.66],
			'one cent'    => [0.01, 0.01],
		];
	}

	#[DataProvider('shareProvider')]
	public function testPartOfTheTransactionGetsTheSamePartOfTheLocalAmount(float $amount, float $expected): void
	{
		$this->assertSame($expected, QontoMulticurrency::currencyAmount($amount, self::trx(9.00, 9.99)));
	}

	public function testCreditNoteGetsANegativeAmount(): void
	{
		$this->assertSame(-44.0, QontoMulticurrency::currencyAmount(-40.00, self::trx(60.00, 66.00)));
	}

	public function testAmountHigherThanTheTransactionGetsMoreThanTheLocalAmount(): void
	{
		// An invoice paid with a credit note in the same transaction
		$this->assertSame(110.0, QontoMulticurrency::currencyAmount(100.00, self::trx(60.00, 66.00)));
	}

	public function testResultIsRoundedToTheNearestCent(): void
	{
		// 1/3 of 1.00 USD is 33.33 cents, 2/3 is 66.67 cents
		$this->assertSame(0.33, QontoMulticurrency::currencyAmount(1.00, self::trx(3.00, 1.00)));
		$this->assertSame(0.67, QontoMulticurrency::currencyAmount(2.00, self::trx(3.00, 1.00)));
	}

	public function testHalfACentIsRoundedAwayFromZero(): void
	{
		// Half of 1 cent
		$this->assertSame(0.01, QontoMulticurrency::currencyAmount(1.00, self::trx(2.00, 0.01)));
		$this->assertSame(-0.01, QontoMulticurrency::currencyAmount(-1.00, self::trx(2.00, 0.01)));
	}

	public function testImputedAmountIsRoundedToTheCentFirst(): void
	{
		// 1.005 is 101 cents of a 1.01 EUR transaction, all of its 2.00 USD (not 100 cents, 1.98 USD)
		$this->assertSame(2.0, QontoMulticurrency::currencyAmount(1.005, self::trx(1.01, 2.00)));
	}

	public function testWholeAmountIsAFloat(): void
	{
		$this->assertSame(11.0, QontoMulticurrency::currencyAmount(10.00, self::trx(10.00, 11.00)));
	}

	public function testImputedAmountGivenAsAStringIsAccepted(): void
	{
		$this->assertSame(3.33, QontoMulticurrency::currencyAmount('3.00', self::trx(9.00, 9.99)));
	}

	public function testDirectionOfTheTransactionDoesNotChangeTheAmount(): void
	{
		$this->assertSame(3.33, QontoMulticurrency::currencyAmount(3.00, self::trx(9.00, 9.99, 'credit')));
		$this->assertSame(3.33, QontoMulticurrency::currencyAmount(3.00, self::trx(9.00, 9.99, 'debit')));
	}

	public function testAmountsInCentsOfTheTransactionAreUsed(): void
	{
		$trx = ['side' => 'debit', 'amount_cents' => 900, 'amount' => 1.0, 'local_amount_cents' => 999, 'local_amount' => 1.0];

		$this->assertSame(3.33, QontoMulticurrency::currencyAmount(3.00, $trx));
	}

	public function testTransactionWithoutAmountGivesZero(): void
	{
		$this->assertSame(0.0, QontoMulticurrency::currencyAmount(3.00, ['side' => 'debit', 'local_amount' => 9.99]));
	}

	public function testTransactionWithoutLocalAmountGivesZero(): void
	{
		$this->assertSame(0.0, QontoMulticurrency::currencyAmount(3.00, ['side' => 'debit', 'amount' => 9.00]));
	}

	public function testZeroImputedAmountGivesZero(): void
	{
		$this->assertSame(0.0, QontoMulticurrency::currencyAmount(0.0, self::trx(9.00, 9.99)));
	}
}
