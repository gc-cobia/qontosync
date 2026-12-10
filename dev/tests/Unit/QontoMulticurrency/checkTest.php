<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// The class loads it with dol_include_once() when it is missing, which does not exist here
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontomulticurrency.class.php';

// Dolibarr function called by QontoTransaction::localCurrency() and QontoMulticurrency::isInLocalCurrency(), copied
// as is from dev/dolibarr/htdocs/core/lib/functions.lib.php (the whole file cannot be loaded: it redefines
// dol_syslog() and getEntity(), and needs a running Dolibarr).
if (!function_exists('dol_strtoupper')) {
	/**
	 * Convert a string to upper. Never use strtolower because it does not works with UTF8 strings.
	 *
	 * @param 	string		$string		        String to encode
	 * @param   string      $encoding           Character set encoding
	 * @return 	string							String converted
	 * @see dol_ucfirst(), dol_ucwords()
	 */
	function dol_strtoupper($string, $encoding = "UTF-8")
	{
		if (function_exists('mb_strtoupper')) {
			return mb_strtoupper($string, $encoding);
		} else {
			return strtoupper($string);
		}
	}
}

/**
 * QontoMulticurrency::check(): whether the invoices paid by a Qonto transaction are all, none or only some of them
 * in a foreign currency that is the local currency of the transaction.
 */
final class checkTest extends TestCase
{
	/** Main currency of the company in these tests */
	private const MAIN = 'EUR';

	/** Qonto transaction on a EUR account, made in the given local currency */
	private static function trx(string $local_currency, float $local_amount = 11.49): array
	{
		return ['side' => 'debit', 'amount' => 10.64, 'currency' => 'EUR', 'local_amount' => $local_amount, 'local_currency' => $local_currency];
	}

	public function testInvoicesAllInTheLocalCurrencyAreAll(): void
	{
		$this->assertSame(QontoMulticurrency::ALL, QontoMulticurrency::check([1 => 'USD', 2 => 'USD'], self::MAIN, self::trx('USD')));
	}

	public function testOneInvoiceInTheLocalCurrencyIsAll(): void
	{
		$this->assertSame(QontoMulticurrency::ALL, QontoMulticurrency::check([1 => 'USD'], self::MAIN, self::trx('USD')));
	}

	public function testInvoicesInTheMainCurrencyAreNone(): void
	{
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'EUR', 2 => 'EUR'], self::MAIN, self::trx('USD')));
	}

	public function testSomeInvoicesInTheLocalCurrencyAndOthersInTheMainCurrencyAreMixed(): void
	{
		$this->assertSame(QontoMulticurrency::MIXED, QontoMulticurrency::check([1 => 'USD', 2 => 'EUR'], self::MAIN, self::trx('USD')));
	}

	public function testSomeInvoicesInTheLocalCurrencyAndOthersInAnotherForeignCurrencyAreMixed(): void
	{
		$this->assertSame(QontoMulticurrency::MIXED, QontoMulticurrency::check([1 => 'GBP', 2 => 'USD'], self::MAIN, self::trx('USD')));
	}

	public function testInvoicesInAForeignCurrencyOtherThanTheLocalOneAreNone(): void
	{
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'GBP'], self::MAIN, self::trx('USD')));
	}

	public function testTransactionInTheMainCurrencyIsNoneEvenForInvoicesInThatCurrency(): void
	{
		// The local currency is the main one: the invoices are not in a foreign currency
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'EUR'], self::MAIN, self::trx('EUR')));
	}

	public function testNoInvoiceIsNone(): void
	{
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([], self::MAIN, self::trx('USD')));
	}

	public function testZeroLocalAmountIsNoneEvenForInvoicesInTheLocalCurrency(): void
	{
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'USD'], self::MAIN, self::trx('USD', 0.0)));
	}

	public function testMissingLocalAmountIsNone(): void
	{
		$trx = ['side' => 'debit', 'amount' => 10.64, 'local_currency' => 'USD'];

		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'USD'], self::MAIN, $trx));
	}

	public function testLocalAmountInCentsIsEnough(): void
	{
		$trx = ['side' => 'debit', 'amount' => 10.64, 'local_amount_cents' => 1149, 'local_currency' => 'USD'];

		$this->assertSame(QontoMulticurrency::ALL, QontoMulticurrency::check([1 => 'USD'], self::MAIN, $trx));
	}

	public function testTransactionWithoutLocalCurrencyIsNone(): void
	{
		$trx = ['side' => 'debit', 'amount' => 10.64, 'local_amount' => 11.49];

		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => 'USD'], self::MAIN, $trx));
		// An invoice without currency does not match a transaction without local currency
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => ''], self::MAIN, $trx));
	}

	public function testInvoiceWithoutCurrencyIsNotInTheLocalCurrency(): void
	{
		$this->assertSame(QontoMulticurrency::NONE, QontoMulticurrency::check([1 => ''], self::MAIN, self::trx('USD')));
		$this->assertSame(QontoMulticurrency::MIXED, QontoMulticurrency::check([1 => 'USD', 2 => ''], self::MAIN, self::trx('USD')));
	}

	public function testCurrenciesAreComparedInUpperCase(): void
	{
		$this->assertSame(QontoMulticurrency::ALL, QontoMulticurrency::check([1 => 'usd'], self::MAIN, self::trx('USD')));
		$this->assertSame(QontoMulticurrency::ALL, QontoMulticurrency::check([1 => 'USD'], self::MAIN, self::trx('usd')));
	}
}
