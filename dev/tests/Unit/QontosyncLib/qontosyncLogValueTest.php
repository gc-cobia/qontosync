<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The function under test, from the working tree
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';

// Dolibarr function that the function calls, copied as is from dev/dolibarr/htdocs/core/lib/functions.lib.php
// (the whole file cannot be loaded: it redefines dol_syslog() and getEntity(), and needs a running Dolibarr).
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
 * qontosyncLogValue(): value that a user or an external source controls, cleaned to be written in the log.
 */
final class qontosyncLogValueTest extends TestCase
{
    public function testCleanValueIsKeptAsIs(): void
    {
        $this->assertSame('11111111-2222-3333-4444-555555555555', qontosyncLogValue('11111111-2222-3333-4444-555555555555', 36));
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function controlCharacters(): array
    {
        return [
            'line feed'         => ["abc\nINFO forged line", 'abcINFO forged line'],
            'carriage return'   => ["abc\rINFO forged line", 'abcINFO forged line'],
            'CR LF'             => ["abc\r\nINFO forged line", 'abcINFO forged line'],
            'tab'               => ["abc\tdef", 'abcdef'],
            'NUL'               => ["abc\0def", 'abcdef'],
            'escape (ANSI)'     => ["abc\e[31mdef", 'abc[31mdef'],
            'DEL'               => ["abc\x7Fdef", 'abcdef'],
            'next line (U+0085)' => ["abc\u{0085}def", 'abcdef'],
        ];
    }

    #[DataProvider('controlCharacters')]
    public function testControlCharactersAreRemoved(string $value, string $expected): void
    {
        $this->assertSame($expected, qontosyncLogValue($value, 100));
    }

    public function testValueIsCutToTheMaximumLengthInCharacters(): void
    {
        $this->assertSame('éé', qontosyncLogValue('éééé', 2));
    }

    public function testControlCharactersAreRemovedBeforeCutting(): void
    {
        $this->assertSame('abcd', qontosyncLogValue("ab\n\ncdef", 4));
    }

    public function testEmptyValueStaysEmpty(): void
    {
        $this->assertSame('', qontosyncLogValue('', 10));
    }

    public function testInvalidUtf8IsReplacedByAFixedText(): void
    {
        $this->assertSame('(invalid UTF-8)', qontosyncLogValue("abc\xC3\x28\ndef", 100));
    }
}
