<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QontoSync\Multicurrency;

// The class loads it with dol_include_once() when it is missing, which does not exist here
require_once __DIR__ . '/../../../../class/reconciliation/transaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/multicurrency.class.php';

/**
 * Multicurrency::closeCode(): how to close an invoice in currency from what is left to pay on it, in its
 * currency and in the main currency, to the cent.
 */
final class closeCodeTest extends TestCase
{
	public function testNothingLeftInEitherCurrencyIsPaid(): void
	{
		$this->assertSame('', Multicurrency::closeCode(0.0, 0.0));
	}

	public function testNothingLeftInCurrencyButADifferenceInTheMainCurrencyIsAnExchangeRateDifference(): void
	{
		$this->assertSame('ExchangeRate', Multicurrency::closeCode(0.0, -0.20));
		$this->assertSame('ExchangeRate', Multicurrency::closeCode(0.0, 0.20));
	}

	public function testExchangeRateCloseCodeIsTheConstant(): void
	{
		$this->assertSame(Multicurrency::CLOSE_CODE_EXCHANGE_RATE, Multicurrency::closeCode(0.0, 1.0));
	}

	/** @return array<string, array{float|string}> Remain to pay in currency */
	public static function leftInCurrencyProvider(): array
	{
		return [
			'two cents'          => [0.02],
			'minus two cents'    => [-0.02],
			'a whole amount'     => [10.80],
			'overpaid'           => [-5.00],
		];
	}

	#[DataProvider('leftInCurrencyProvider')]
	public function testSomethingLeftInCurrencyStaysOpen(float|string $remain_currency): void
	{
		$this->assertNull(Multicurrency::closeCode($remain_currency, 0.0));
		$this->assertNull(Multicurrency::closeCode($remain_currency, 0.20));
	}

	public function testOneCentLeftInCurrencyIsNothingLeft(): void
	{
		$this->assertSame('', Multicurrency::closeCode(0.01, 0.0));
		$this->assertSame('', Multicurrency::closeCode(-0.01, 0.0));
	}

	public function testOneCentLeftInTheMainCurrencyIsNothingLeft(): void
	{
		$this->assertSame('', Multicurrency::closeCode(0.0, 0.01));
		$this->assertSame('', Multicurrency::closeCode(0.0, -0.01));
	}

	public function testTwoCentsLeftInTheMainCurrencyIsAnExchangeRateDifference(): void
	{
		$this->assertSame('ExchangeRate', Multicurrency::closeCode(0.0, 0.02));
		$this->assertSame('ExchangeRate', Multicurrency::closeCode(0.0, -0.02));
	}

	public function testRemainsGivenAsStringsAreAccepted(): void
	{
		// getRemainToPay() returns the result of price2num(), a string
		$this->assertSame('', Multicurrency::closeCode('0', '0'));
		$this->assertSame('ExchangeRate', Multicurrency::closeCode('0', '-0.2'));
		$this->assertNull(Multicurrency::closeCode('10.8', '0'));
	}

	public function testRemainIsRoundedToTheCent(): void
	{
		// 0.014 rounds to one cent, 0.016 to two
		$this->assertSame('', Multicurrency::closeCode(0.014, 0.0));
		$this->assertNull(Multicurrency::closeCode(0.016, 0.0));
	}
}
