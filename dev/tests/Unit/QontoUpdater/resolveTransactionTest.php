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
// Replaced with a mock in the tests
require_once __DIR__ . '/../../../../class/qontoapi.class.php';

// Dolibarr function called by qontosyncLogValue() when a failed fetch is logged, copied as is from
// dev/dolibarr/htdocs/core/lib/functions.lib.php (the whole file cannot be loaded: it redefines dol_syslog() and
// getEntity(), and needs a running Dolibarr).
if (!function_exists('dol_substr')) {
	/**
	 * Make a substring. Works even if mbstring module is not enabled for better compatibility.
	 *
	 * @param	string		$string				String to scan
	 * @param	int			$start				Start position (0 for first char)
	 * @param	int|null	$length				Length (in nb of characters or nb of bytes depending on trunconbytes param)
	 * @param   string		$stringencoding		Page code used for input string encoding
	 * @param	int			$trunconbytes		1=Length is max of bytes instead of max of characters
	 * @return  string							substring
	 */
	function dol_substr($string, $start, $length = null, $stringencoding = '', $trunconbytes = 0)
	{
		global $langs;

		if (empty($stringencoding)) {
			$stringencoding = (empty($langs) ? 'UTF-8' : $langs->charset_output);
		}

		$ret = '';
		if (empty($trunconbytes)) {
			if (function_exists('mb_substr')) {
				$ret = mb_substr($string, $start, $length, $stringencoding);
			} else {
				$ret = substr($string, $start, $length);
			}
		} else {
			if (function_exists('mb_strcut')) {
				$ret = mb_strcut($string, $start, $length, $stringencoding);
			} else {
				$ret = substr($string, $start, $length);
			}
		}
		return $ret;
	}
}

/**
 * QontoUpdater::resolveTransaction(): the Qonto transaction of an array (used as is) or of an ID (fetched from the API).
 *
 * The method is private and only needs the API handler: the updater is created without its constructor (which asks for
 * a database handler), the mocked API is set in its private property, and the method is called through reflection.
 */
final class resolveTransactionTest extends TestCase
{
    /** @return array{QontoUpdater, \PHPUnit\Framework\MockObject\MockObject&QontoApi} */
    private function updaterWithApi(): array
    {
        $api = $this->createMock(QontoApi::class);
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('api')->setValue($updater, $api);

        return [$updater, $api];
    }

    private function resolve(QontoUpdater $updater, array|string $qonto_data): ?array
    {
        return (new ReflectionMethod($updater, 'resolveTransaction'))->invoke($updater, $qonto_data);
    }

    public function testArrayIsReturnedAsIsWithoutCallingTheApi(): void
    {
        [$updater, $api] = $this->updaterWithApi();
        $api->expects($this->never())->method('getTransaction');
        $trx = ['id' => 'abc', 'side' => 'credit', 'amount' => 10.0];

        $this->assertSame($trx, $this->resolve($updater, $trx));
    }

    /** @return array<string, array{array}> */
    public static function arrayWithoutIdProvider(): array
    {
        return [
            'empty array'   => [[]],
            'no ID'         => [['side' => 'credit', 'amount' => 10.0]],
            'blank ID'      => [['id' => " \t\n", 'side' => 'credit']],
            'non scalar ID' => [['id' => ['abc'], 'side' => 'credit']],
        ];
    }

    #[DataProvider('arrayWithoutIdProvider')]
    public function testArrayWithoutIdGivesNullWithoutCallingTheApi(array $trx): void
    {
        [$updater, $api] = $this->updaterWithApi();
        $api->expects($this->never())->method('getTransaction');

        $this->assertNull($this->resolve($updater, $trx));
    }

    /** @return array<string, array{string}> */
    public static function blankIdProvider(): array
    {
        return [
            'empty'      => [''],
            'spaces'     => ['   '],
            'tab and LF' => ["\t\n"],
        ];
    }

    #[DataProvider('blankIdProvider')]
    public function testBlankIdGivesNullWithoutCallingTheApi(string $id): void
    {
        [$updater, $api] = $this->updaterWithApi();
        $api->expects($this->never())->method('getTransaction');

        $this->assertNull($this->resolve($updater, $id));
    }

    public function testIdIsFetchedFromTheApiAfterTrimming(): void
    {
        [$updater, $api] = $this->updaterWithApi();
        $trx = ['id' => 'abc', 'side' => 'debit', 'amount' => 5.5];
        $api->expects($this->once())->method('getTransaction')->with('abc')->willReturn($trx);

        $this->assertSame($trx, $this->resolve($updater, "  abc \n"));
    }

    /** @return array<string, array{array|false}> */
    public static function failedFetchProvider(): array
    {
        return [
            'API error'          => [false],
            'empty transaction'  => [[]],
            'transaction without ID' => [['side' => 'debit', 'amount' => 5.5]],
        ];
    }

    #[DataProvider('failedFetchProvider')]
    public function testFailedFetchGivesNull(array|false $apiResult): void
    {
        [$updater, $api] = $this->updaterWithApi();
        $api->expects($this->once())->method('getTransaction')->with('abc')->willReturn($apiResult);

        $this->assertNull($this->resolve($updater, 'abc'));
    }
}
