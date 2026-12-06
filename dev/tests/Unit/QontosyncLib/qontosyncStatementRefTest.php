<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The function under test, from the working tree
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';

// Dolibarr functions that the function calls, copied as is from dev/dolibarr/htdocs/core/lib/functions.lib.php
// (the whole file cannot be loaded: it redefines dol_syslog() and getEntity(), and needs a running Dolibarr).
// They read the constant of the setup in the global $conf, which each test sets.
if (!function_exists('getDolGlobalString')) {
	/**
	 * Return a Dolibarr global constant string value
	 *
	 * @param 	string 				$key 		Key to return value, return $default if not set
	 * @param 	string|int|float 	$default 	Value to return if not defined
	 * @return 	string							Value returned
	 * @see getDolUserString()
	 */
	function getDolGlobalString($key, $default = '')
	{
		global $conf;
		return (string) (isset($conf->global->$key) ? $conf->global->$key : $default);
	}
}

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

if (!function_exists('utf8_check')) {
	/**
	 *	Check if a string is in UTF8. Seems similar to utf8_valid() but in pure PHP.
	 *
	 *	@param	null|string|int	$str    String to check
	 *	@return	boolean					True if string is UTF8 or ISO compatible with UTF8, False if not (ISO with special non utf8 char or Binary)
	 *	@see utf8_valid()
	 */
	function utf8_check($str)
	{
		$str = (string) $str;	// Sometimes string is an int.

		// We must use here a binary strlen function (so not dol_strlen)
		$strLength = strlen($str);
		for ($i = 0; $i < $strLength; $i++) {
			if (ord($str[$i]) < 0x80) {
				continue; // 0bbbbbbb
			} elseif ((ord($str[$i]) & 0xE0) == 0xC0) {
				$n = 1; // 110bbbbb
			} elseif ((ord($str[$i]) & 0xF0) == 0xE0) {
				$n = 2; // 1110bbbb
			} elseif ((ord($str[$i]) & 0xF8) == 0xF0) {
				$n = 3; // 11110bbb
			} elseif ((ord($str[$i]) & 0xFC) == 0xF8) {
				$n = 4; // 111110bb
			} elseif ((ord($str[$i]) & 0xFE) == 0xFC) {
				$n = 5; // 1111110b
			} else {
				return false; // Does not match any model
			}
			for ($j = 0; $j < $n; $j++) { // n bytes matching 10bbbbbb follow ?
				if ((++$i == strlen($str)) || ((ord($str[$i]) & 0xC0) != 0x80)) {
					return false;
				}
			}
		}
		return true;
	}
}

if (!function_exists('dol_string_unaccent')) {
	/**
	 *	Clean a string from all accent characters to be used as ref, login or by dol_sanitizeFileName
	 *
	 *	@param	string	$str			String to clean. Must be an ascii or utf8 string without any htmlentities.
	 *	@return string   	       		Cleaned string
	 *
	 * 	@see    		dol_sanitizeFilename(), dol_string_nospecial()
	 */
	function dol_string_unaccent($str)
	{
		if (is_null($str)) {
			return '';
		}

		if (utf8_check($str)) {
			if (extension_loaded('intl') && getDolGlobalString('MAIN_UNACCENT_USE_TRANSLITERATOR')) {
				$transliterator = Transliterator::createFromRules(':: Any-Latin; :: Latin-ASCII; :: NFD; :: [:Nonspacing Mark:] Remove; :: NFC;', Transliterator::FORWARD);
				return $transliterator->transliterate($str);
			}
			// See http://www.utf8-chartable.de/
			$string = rawurlencode($str);
			$replacements = array(
				'%C3%80' => 'A', '%C3%81' => 'A', '%C3%82' => 'A', '%C3%83' => 'A', '%C3%84' => 'A', '%C3%85' => 'A',
				'%C3%87' => 'C',
				'%C3%88' => 'E', '%C3%89' => 'E', '%C3%8A' => 'E', '%C3%8B' => 'E',
				'%C3%8C' => 'I', '%C3%8D' => 'I', '%C3%8E' => 'I', '%C3%8F' => 'I',
				'%C3%91' => 'N',
				'%C3%92' => 'O', '%C3%93' => 'O', '%C3%94' => 'O', '%C3%95' => 'O', '%C3%96' => 'O', '%C5%90' => 'O',
				'%C5%A0' => 'S',
				'%C3%99' => 'U', '%C3%9A' => 'U', '%C3%9B' => 'U', '%C3%9C' => 'U', '%C5%B0' => 'U',
				'%C3%9D' => 'Y', '%C5%B8' => 'y',
				'%C3%A0' => 'a', '%C3%A1' => 'a', '%C3%A2' => 'a', '%C3%A3' => 'a', '%C3%A4' => 'a', '%C3%A5' => 'a',
				'%C3%A7' => 'c',
				'%C3%A8' => 'e', '%C3%A9' => 'e', '%C3%AA' => 'e', '%C3%AB' => 'e',
				'%C3%AC' => 'i', '%C3%AD' => 'i', '%C3%AE' => 'i', '%C3%AF' => 'i',
				'%C3%B1' => 'n',
				'%C3%B2' => 'o', '%C3%B3' => 'o', '%C3%B4' => 'o', '%C3%B5' => 'o', '%C3%B6' => 'o', '%C5%91' => 'o',
				'%C5%A1' => 's',
				'%C3%B9' => 'u', '%C3%BA' => 'u', '%C3%BB' => 'u', '%C3%BC' => 'u', '%C5%B1' => 'u',
				'%C3%BD' => 'y', '%C3%BF' => 'y',
				'%CC%80' => '',
				'%CC%81' => '',
				'%CC%82' => '',
				'%CC%83' => '',
				'%CC%84' => '',
				'%CC%85' => '',
				'%CC%86' => '',
				'%CC%87' => '',
				'%CC%88' => '',
				'%CC%89' => '',
				'%CC%8A' => '',
				'%CC%8B' => '',
				'%CC%8C' => '',
				'%CC%8D' => '',
				'%CC%8E' => '',
				'%CC%8F' => '',
				'%CC%90' => '',
				'%CC%91' => '',
				'%CC%A7' => ''
			);
			$string = strtr($string, $replacements);
			return rawurldecode($string);
		} else {
			// See http://www.ascii-code.com/
			$string = strtr(
				$str,
				"\xC0\xC1\xC2\xC3\xC4\xC5\xC7
				\xC8\xC9\xCA\xCB\xCC\xCD\xCE\xCF\xD0\xD1
				\xD2\xD3\xD4\xD5\xD8\xD9\xDA\xDB\xDD
				\xE0\xE1\xE2\xE3\xE4\xE5\xE7\xE8\xE9\xEA\xEB
				\xEC\xED\xEE\xEF\xF0\xF1\xF2\xF3\xF4\xF5\xF8
				\xF9\xFA\xFB\xFC\xFD\xFF",
				"AAAAAAC
				EEEEIIIIDN
				OOOOOUUUY
				aaaaaaceeee
				iiiidnooooo
				uuuuyy"
			);
			$string = strtr($string, array("\xC4" => "Ae", "\xC6" => "AE", "\xD6" => "Oe", "\xDC" => "Ue", "\xDE" => "TH", "\xDF" => "ss", "\xE4" => "ae", "\xE6" => "ae", "\xF6" => "oe", "\xFC" => "ue", "\xFE" => "th"));
			return $string;
		}
	}
}

if (!function_exists('dol_string_nospecial')) {
	/**
	 *	Clean a string from all punctuation characters to use it as a ref or login.
	 *  This is a more complete function than dol_sanitizeFileName().
	 *
	 *	@param	string			$str            	String to clean
	 * 	@param	string			$newstr				String to replace forbidden chars with
	 *  @param  string[]|string	$badcharstoreplace  Array of forbidden characters to replace. Use '' to keep default list.
	 *  @param  string[]|string	$badcharstoremove   Array of forbidden characters to remove. Use '' to keep default list.
	 *  @param	int<0,1>		$keepspaces			1=Do not treat space as a special char to replace or remove
	 * 	@return string          					Cleaned string
	 *
	 * 	@see    		dol_sanitizeFilename(), dol_string_unaccent(), dol_string_nounprintableascii()
	 */
	function dol_string_nospecial($str, $newstr = '_', $badcharstoreplace = '', $badcharstoremove = '', $keepspaces = 0)
	{
		$forbidden_chars_to_replace = array("'", "/", "\\", ":", "*", "?", "\"", "<", ">", "|", "[", "]", ",", ";", "=", '°', '$', ';'); // more complete than dol_sanitizeFileName
		if (empty($keepspaces)) {
			$forbidden_chars_to_replace[] = " ";
		}
		$forbidden_chars_to_remove = array();
		//$forbidden_chars_to_remove=array("(",")");

		if (is_array($badcharstoreplace)) {
			$forbidden_chars_to_replace = $badcharstoreplace;
		}
		if (is_array($badcharstoremove)) {
			$forbidden_chars_to_remove = $badcharstoremove;
		}

		// @phan-suppress-next-line PhanPluginSuspiciousParamOrderInternal
		return str_replace($forbidden_chars_to_replace, $newstr, str_replace($forbidden_chars_to_remove, "", $str));
	}
}

if (!function_exists('dol_sanitizeFileName')) {
	/**
	 *	Clean a string to use it as a file name.
	 *  Replace also '--' and ' -' strings, they are used for parameters separation (Note: ' - ' is allowed).
	 *
	 *	@param	string|null	$str            String to clean
	 * 	@param	string		$newstr			String to replace bad chars with.
	 *  @param	int	    	$unaccent		1=Remove also accent (default), 0 do not remove them
	 *  @param	int			$includequotes	1=Include simple quotes (double is already included by default)
	 *  @param	int	    	$allowdash		1=Allow dash char after a space and before a string, 0 do not allow
	 *	@return string      	    		String cleaned
	 *
	 * 	@see        	dol_string_nospecial(), dol_string_unaccent(), dol_sanitizePathName()
	 */
	function dol_sanitizeFileName($str, $newstr = '_', $unaccent = 1, $includequotes = 0, $allowdash = 0)
	{
		$str = (string) $str;

		// List of special chars for filenames in windows are defined on page https://docs.microsoft.com/en-us/windows/win32/fileio/naming-a-file
		// Char '>' '<' '|' '$' and ';' are special chars for shells.
		// Char '/' and '\' are file delimiters.
		// Chars '--' can be used into filename to inject special parameters like --use-compress-program to make command with file as parameter making remote execution of command
		$filesystem_forbidden_chars = array('<', '>', '/', '\\', '?', '*', '|', '"', ':', '°', '$', ';', '`');
		if ($includequotes) {
			$filesystem_forbidden_chars[] = "'";
		}
		$tmp = dol_string_nospecial($unaccent ? dol_string_unaccent($str) : $str, $newstr, $filesystem_forbidden_chars);
		$tmp = preg_replace('/\-\-+/', '_', $tmp);
		if (empty($allowdash)) {
			$tmp = preg_replace('/\s+\-([^\s])/', ' _$1', $tmp);
			$tmp = preg_replace('/\s+\-$/', '', $tmp);
		}
		$tmp = str_replace('..', '', $tmp);
		$tmp = str_replace('~', $newstr, $tmp);
		$tmp = preg_replace('/\s{2,}/', ' ', $tmp);

		return $tmp;
	}
}

/**
 * qontosyncStatementRef(): bank statement reference built from the QONTOSYNC_STATEMENT_FORMAT setup, or from a given format.
 */
final class qontosyncStatementRefTest extends TestCase
{
    /** 2025-06-15 15:06:40 UTC: the same month and year in every time zone */
    private const MID_2025 = 1750000000;

    /** 2026-01-01 00:00:00 UTC */
    private const NEW_YEAR_2026 = 1767225600;

    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->format(null);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        unset($GLOBALS['conf']);
    }

    /** Sets the QONTOSYNC_STATEMENT_FORMAT constant of the setup, null for a constant that does not exist. */
    private function format(?string $format): void
    {
        $GLOBALS['conf'] = (object) ['global' => (object) ($format === null ? [] : ['QONTOSYNC_STATEMENT_FORMAT' => $format])];
    }

    private function ref(int $timestamp, ?string $format = null): string
    {
        return qontosyncStatementRef($timestamp, $format);
    }

    public function testDefaultFormatIsYearAndMonth(): void
    {
        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    /** @return array<string, array{string}> */
    public static function emptyFormatProvider(): array
    {
        return [
            'empty'  => [''],
        ];
    }

    #[DataProvider('emptyFormatProvider')]
    public function testEmptyFormatFallsBackToTheDefault(string $format): void
    {
        $this->format($format);

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    public function testFormatZeroIsAFormatLikeAnother(): void
    {
        $this->format('0');

        $this->assertSame('0', $this->ref(self::MID_2025));
    }

    public function testCustomFormat(): void
    {
        $this->format('{Y}{m}{d}');

        $this->assertSame('20250615', $this->ref(self::MID_2025));
    }

    public function testTextAroundThePlaceholdersIsKept(): void
    {
        $this->format('REL-{Y}-{m}');

        $this->assertSame('REL-2025-06', $this->ref(self::MID_2025));
    }

    public function testSamePlaceholderCanBeRepeated(): void
    {
        $this->format('{Y}-{Y}');

        $this->assertSame('2025-2025', $this->ref(self::MID_2025));
    }

    public function testFormatWithoutPlaceholderIsKeptAsIs(): void
    {
        $this->format('FIXED');

        $this->assertSame('FIXED', $this->ref(self::MID_2025));
    }

    public function testUnclosedBraceIsKeptAsIs(): void
    {
        $this->format('{Y');

        $this->assertSame('{Y', $this->ref(self::MID_2025));
    }

    public function testDateIsReadInTheDefaultTimeZone(): void
    {
        $this->assertSame('2026-01', $this->ref(self::NEW_YEAR_2026));

        date_default_timezone_set('America/New_York');

        $this->assertSame('2025-12', $this->ref(self::NEW_YEAR_2026));
    }

    public function testTimestampZeroIsTheEpoch(): void
    {
        $this->assertSame('1970-01', $this->ref(0));
    }

    public function testForbiddenCharactersOfAFileNameAreReplaced(): void
    {
        $this->format('{d}/{m}:{Y}');

        $this->assertSame('15_06_2025', $this->ref(self::MID_2025));
    }

    public function testPlaceholderIsAnyDateFormat(): void
    {
        $this->format('{Y-m}');

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    public function testEmptyBracesAreKeptAsIs(): void
    {
        $this->format('A{}B');

        $this->assertSame('A{}B', $this->ref(self::MID_2025));
    }

    public function testTimeOfTheDayIsUsed(): void
    {
        $this->format('{H}h{i}m{s}');

        $this->assertSame('15h06m40', $this->ref(self::MID_2025));
    }

    public function testTimestampBeforeTheEpochIsKept(): void
    {
        $this->assertSame('1969-12', $this->ref(-86400));
    }

    public function testFormatOfSpacesOnlyFallsBackToTheDefault(): void
    {
        $this->format("  \t ");

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    /** @return array<string, array{string, string}> Format, reference */
    public static function spacesAroundProvider(): array
    {
        return [
            'before'                    => ['  A', 'A'],
            'after'                     => ['A  ', 'A'],
            'both sides'                => [' A ', 'A'],
            'tab and line breaks'       => ["\tA\r\n", 'A'],
            'inside is kept'            => ['A B', 'A B'],
            'around a placeholder'      => [' {Y} ', '2025'],
        ];
    }

    #[DataProvider('spacesAroundProvider')]
    public function testSpacesAroundTheReferenceAreRemoved(string $format, string $expected): void
    {
        $this->format($format);

        $this->assertSame($expected, $this->ref(self::MID_2025));
    }

    public function testSpacesAtTheStartAreRemovedBeforeTheCut(): void
    {
        $this->format('  ' . str_repeat('A', 50));

        $this->assertSame(str_repeat('A', 50), $this->ref(self::MID_2025));
    }

    /** @return array<string, array{string, string}> Format, reference */
    public static function invisibleCharactersProvider(): array
    {
        return [
            'line feed'                 => ["A\nB", 'AB'],
            'carriage return'           => ["A\rB", 'AB'],
            'tab'                       => ["A\tB", 'AB'],
            'NUL'                       => ["A\x00B", 'AB'],
            'DEL'                       => ["A\x7FB", 'AB'],
            'unit separator'            => ["A\x1FB", 'AB'],
            'right-to-left override'    => ["A\u{202E}B", 'AB'],
            'zero width space'          => ["A\u{200B}B", 'AB'],
            'byte order mark'           => ["\u{FEFF}A", 'A'],
            'soft hyphen'               => ["A\u{00AD}B", 'AB'],
            'several in a row'          => ["A\n\x00\u{200B}B", 'AB'],
            'non-breaking space kept'   => ["A\u{00A0}B", "A\u{00A0}B"],
            'letters with accents'      => ["日本", '日本'],
        ];
    }

    #[DataProvider('invisibleCharactersProvider')]
    public function testControlAndInvisibleCharactersAreRemoved(string $format, string $expected): void
    {
        $this->format($format);

        $this->assertSame($expected, $this->ref(self::MID_2025));
    }

    public function testFormatOfControlCharactersOnlyFallsBackToTheDefault(): void
    {
        $this->format("\x00\n\u{200B}");

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    /** @return array<string, array{string}> */
    public static function dotsOnlyProvider(): array
    {
        return [
            'one dot'                   => ['.'],
            'three dots'                => ['...'],
            'dots and a space'          => ['. .'],
            'two dots'                  => ['..'],
        ];
    }

    #[DataProvider('dotsOnlyProvider')]
    public function testReferenceOfDotsOnlyFallsBackToTheDefault(string $format): void
    {
        $this->format($format);

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    public function testDotsNextToOtherCharactersAreKept(): void
    {
        $this->format('A.');
        $this->assertSame('A.', $this->ref(self::MID_2025));

        $this->format('.A');
        $this->assertSame('.A', $this->ref(self::MID_2025));
    }

    public function testSpaceLeftAtTheEndByTheCutIsRemoved(): void
    {
        // The 50th character is a space
        $this->format(str_repeat('A', 49) . ' B');

        $this->assertSame(str_repeat('A', 49), $this->ref(self::MID_2025));
    }

    public function testGivenFormatIsUsedInsteadOfTheSetup(): void
    {
        $this->format('{Y}');

        $this->assertSame('06', $this->ref(self::MID_2025, '{m}'));
    }

    public function testEmptyGivenFormatIsTheDefaultEvenIfTheSetupHasOne(): void
    {
        $this->format('{Y}');

        $this->assertSame('2025-06', $this->ref(self::MID_2025, ''));
    }

    public function testGivenFormatWithNothingLeftFallsBackToTheDefault(): void
    {
        $this->assertSame('2025-06', $this->ref(self::MID_2025, '..'));
        $this->assertSame('2025-06', $this->ref(self::MID_2025, '  '));
    }

    public function testSetupIsReadWhenNoFormatIsGiven(): void
    {
        $this->format('{Y}');

        $this->assertSame('2025', $this->ref(self::MID_2025, null));
    }

    /** @return array<string, array{string, string}> Format, reference */
    public static function sanitizedFormatProvider(): array
    {
        return [
            'accents are removed'        => ['Relevé-{Y}', 'Releve-2025'],
            'double dash is replaced'    => ['A--B', 'A_B'],
            'double dot is removed'      => ['A..B', 'AB'],
            'tilde is replaced'          => ['A~B', 'A_B'],
            'spaces are squeezed'        => ['A   B', 'A B'],
        ];
    }

    #[DataProvider('sanitizedFormatProvider')]
    public function testReferenceIsSanitizedAsAFileName(string $format, string $expected): void
    {
        $this->format($format);

        $this->assertSame($expected, $this->ref(self::MID_2025));
    }

    public function testReferenceIsCutAfterTheSanitizing(): void
    {
        // The two dots are removed, so the "B" that follows them is the 50th character
        $this->format(str_repeat('A', 49) . '..B');

        $this->assertSame(str_repeat('A', 49) . 'B', $this->ref(self::MID_2025));
    }

    public function testQuoteIsKept(): void
    {
        $this->format("A'B");

        $this->assertSame("A'B", $this->ref(self::MID_2025));
    }

    public function testDashAfterASpaceIsReplaced(): void
    {
        $this->format('A -B');

        $this->assertSame('A _B', $this->ref(self::MID_2025));
    }

    public function testFormatMadeOfRemovedCharactersFallsBackToTheDefault(): void
    {
        $this->format('..');

        $this->assertSame('2025-06', $this->ref(self::MID_2025));
    }

    public function testPlaceholderIsGivenToDateAsIs(): void
    {
        // Spaces and braces inside the braces are part of the date format ('a' is "am"/"pm")
        $this->format('A{ Y}');
        $this->assertSame('A 2025', $this->ref(self::MID_2025));

        $this->format('{a{Y}');
        $this->assertSame('pm{2025', $this->ref(self::MID_2025));
    }

    public function testReferenceOfFiftyCharactersIsKept(): void
    {
        $this->format(str_repeat('A', 50));

        $this->assertSame(str_repeat('A', 50), $this->ref(self::MID_2025));
    }

    public function testReferenceIsCutAtFiftyCharacters(): void
    {
        $this->format(str_repeat('A', 51));

        $this->assertSame(str_repeat('A', 50), $this->ref(self::MID_2025));
    }

    public function testReferenceIsCutAfterThePlaceholdersAreReplaced(): void
    {
        // 49 characters then "{Y}" (3 characters in the format, 4 once replaced): 53 characters, cut at 50
        $this->format(str_repeat('A', 49) . '{Y}');

        $this->assertSame(str_repeat('A', 49) . '2', $this->ref(self::MID_2025));
    }

    public function testReferenceIsCutInCharactersNotInBytes(): void
    {
        $this->format(str_repeat('日', 51));

        $this->assertSame(str_repeat('日', 50), $this->ref(self::MID_2025));
    }
}
