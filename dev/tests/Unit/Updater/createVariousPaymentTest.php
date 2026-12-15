<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use QontoSync\Api;
use QontoSync\Updater;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/account.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/transaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/updater.class.php';

// Dolibarr functions that the method and the real Transaction and qontosyncStatementRef() call, copied as is from
// dev/dolibarr/htdocs/core/lib/functions.lib.php (the whole file cannot be loaded: it redefines dol_syslog() and
// getEntity(), and needs a running Dolibarr). They read the setup and the enabled modules in the global $conf, which
// each test sets.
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

if (!function_exists('getDolGlobalInt')) {
	/**
	 * Return a Dolibarr global constant int value.
	 * The constants $conf->global->xxx are loaded by the script master.inc.php included at begin of any PHP page.
	 *
	 * @param string 	$key 		Key to return value, return $default if not set
	 * @param int 		$default 	Value to return if not defined
	 * @return int					Value returned
	 * @see getDolUserInt()
	 */
	function getDolGlobalInt($key, $default = 0)
	{
		global $conf;
		return (int) (isset($conf->global->$key) ? $conf->global->$key : $default);
	}
}

if (!defined('MODULE_MAPPING')) {
	/**
	 * This mapping defines the conversion to the current internal
	 * names from the alternative allowed names (including effectively deprecated
	 * and future new names not yet used as internal names).
	 *
	 * This allows to map any temporary or future name to the effective internal name.
	 * The value is typically the name of module's root directory.
	 */
	define(
		'MODULE_MAPPING',
		array(
			// Map deprecated names to new names
			'adherent' => 'member',  // Has new directory
			'member_type' => 'adherent_type',   // No directory, but file called adherent_type
			'banque' => 'bank',   // Has new directory
			'contrat' => 'contract', // Has new directory
			'entrepot' => 'stock',   // Has new directory
			'projet'  => 'project', // Has new directory
			'categorie' => 'category', // Has old directory
			'commande' => 'order',    // Has old directory
			'expedition' => 'shipping', // Has old directory
			'facture' => 'invoice', // Has old directory
			'fichinter' => 'intervention', // Has old directory
			'ficheinter' => 'intervention',  // Backup for 'fichinter'
			'propale' => 'propal', // Has old directory
			'societe' => 'thirdparty',  // Has old directory
			'socpeople' => 'contact', // Has old directory
			'fournisseur' => 'supplier',  // Has old directory

			'actioncomm' => 'agenda',  // NO module directory (public dir agenda)
			'product_price' => 'productprice', // NO directory
			'product_fournisseur_price' => 'productsupplierprice', // NO directory
		)
	);
}

if (!function_exists('isModEnabled')) {
	/**
	 * Is Dolibarr module enabled
	 *
	 * @param 	string 	$module 	Module name to check
	 * @return 	boolean				True if module is enabled
	 */
	function isModEnabled($module)
	{
		global $conf;

		// Fix old names (map to new names)
		$arrayconv = MODULE_MAPPING;
		$arrayconvbis = array_flip(MODULE_MAPPING);

		if (!getDolGlobalString('MAIN_USE_NEW_SUPPLIERMOD')) {
			// Special cases: both use the same module.
			$arrayconv['supplier_order'] = 'fournisseur';
			$arrayconv['supplier_invoice'] = 'fournisseur';
		}

		$module_alt = $module;
		if (!empty($arrayconv[$module])) {
			$module_alt = $arrayconv[$module];
		}
		$module_bis = $module;
		if (!empty($arrayconvbis[$module])) {
			$module_bis = $arrayconvbis[$module];
		}

		return !empty($conf->modules[$module]) || !empty($conf->modules[$module_alt]) || !empty($conf->modules[$module_bis]);
	}
}

/**
 * Updater::createVariousPayment(): create a Dolibarr various payment from a Qonto transaction and link its bank
 * line to the transaction, in one SQL transaction.
 *
 * The updater is created without its constructor, and the database handler, the bank account and the API are set in
 * its private properties.
 *
 * Each test runs in its own process (class attribute), where stand-ins of PaymentVarious, Matching, Api,
 * AccountLine and ExtraFields are defined (the method does not load the real ones when the classes exist), as well as
 * getEntity() (only entity 1 is allowed). linkTransaction(), Transaction and qontosyncStatementRef() are the real
 * ones. The stand-ins take their data from the database handler and record what is done in $db->calls:
 * - $db->linked: what Matching::isLinked() returns (0 = not linked);
 * - $db->createResult, $db->fkBank: what PaymentVarious::create() returns, and the bank line it sets (0 = none);
 * - $db->line: properties set by AccountLine::fetch() (null = the bank line does not exist);
 * - $db->apiTransaction: what Api::getTransaction() returns.
 * The bank line has no extrafield row yet (fetch_object() returns false), as a line just created by the payment.
 */
#[RunTestsInSeparateProcesses]
final class createVariousPaymentTest extends TestCase
{
    private const QONTO_ID = '11111111-2222-3333-4444-555555555555';

    private object $db;

    /**
     * Defines the stand-ins and the globals, in the process of the test
     *
     * @param array<string,mixed>|null $line Properties of the bank line set by the payment (null = it does not exist)
     */
    private function setUpStandIns(?array $line = ['fk_account' => 7], bool $accounting = false): void
    {
        if (!function_exists('getEntity')) {
            /** Stand-in for the Dolibarr function: only entity 1 is in the scope (the real one needs $hookmanager and $conf). */
            function getEntity($element, $shared = 1, $currentobject = null) { return '1'; }
        }
        $GLOBALS['conf'] = (object) [
            'global'  => (object) ['QONTOSYNC_PM_TRANSFER' => '4', 'QONTOSYNC_PM_CARD' => '6'],
            'modules' => $accounting ? ['accounting' => 'accounting'] : [],
        ];
        $GLOBALS['user'] = (object) ['id' => 3];

        // Matching and Api are in the namespace of the module, the other stand-ins in the global one
        eval('
            namespace QontoSync;
            class Matching {
                private $db;
                public function __construct($db, $account) { $this->db = $db; }
                public function isLinked(string $qonto_id, bool $cache = true)
                {
                    $this->db->calls[] = ["isLinked", $qonto_id, $cache];
                    return $this->db->linked;
                }
            }
            class Api {
                public $db;
                public function getTransaction($id)
                {
                    $this->db->calls[] = ["getTransaction", $id];
                    return $this->db->apiTransaction;
                }
            }
        ');
        eval('
            class PaymentVarious {
                public $db;
                public $id;
                public $fk_bank;
                public $datev;
                public $datep;
                public $amount;
                public $sens;
                public $fk_account;
                public $label;
                public $num_payment;
                public $type_payment;
                public $accountancy_code;
                public function __construct($db) { $this->db = $db; }
                public function create($user)
                {
                    $this->db->calls[] = ["create", array_diff_key(get_object_vars($this), ["db" => 1]), $user];
                    if ($this->db->createResult > 0) {
                        $this->id = $this->db->createResult;
                        $this->fk_bank = $this->db->fkBank;
                    }
                    return $this->db->createResult;
                }
            }
            class AccountLine {
                public $db;
                public $table_element = "bank";
                public $fk_account;
                public $num_releve;
                public $array_options = [];
                public function __construct($db) { $this->db = $db; }
                public function fetch($id)
                {
                    $this->db->calls[] = ["fetch", $id];
                    if ($this->db->line === null) return 0;
                    foreach ($this->db->line as $key => $value) $this->$key = $value;
                    return 1;
                }
                public function fetch_optionals() {}
                public function insertExtraFields()
                {
                    $this->db->calls[] = ["insertExtraFields", $this->array_options];
                    return 1;
                }
                public function update_conciliation($user, $cat, $conciliated = 0)
                {
                    $this->db->calls[] = ["update_conciliation", $conciliated, $this->num_releve];
                    return 1;
                }
            }
            class ExtraFields {
                public function __construct($db) {}
                public function fetch_name_optionals_label($table) {}
            }
        ');
        $this->db = new class {
            public int $linked = 0;
            public int $createResult = 12;
            public int $fkBank = 42;
            public ?array $line = null;
            public mixed $apiTransaction = null;
            public int $transaction_opened = 0;
            /** @var array<int,array> */
            public array $calls = [];

            public function prefix(): string { return 'llx_'; }
            public function begin(): void { $this->calls[] = ['begin']; $this->transaction_opened = 1; }
            public function commit(): void { $this->calls[] = ['commit']; $this->transaction_opened = 0; }
            public function rollback(): void { $this->calls[] = ['rollback']; $this->transaction_opened = 0; }
            public function query(string $sql): object { return (object) ['result' => true]; }
            public function fetch_object($resql): false { return false; }
            public function free($resql): void {}
        };
        $this->db->line = $line;
    }

    /** @return array<string,mixed> A settled 12.50 credit by transfer */
    private static function transaction(array $override = []): array
    {
        return $override + [
            'id'             => self::QONTO_ID,
            'side'           => 'credit',
            'operation_type' => 'transfer',
            'amount'         => 12.5,
            'amount_cents'   => 1250,
            'label'          => 'CABINET LEROY AVOCATS',
            'reference'      => 'FA2026-0033',
            'emitted_at'     => '2026-03-12T09:12:44.000Z',
            'settled_at'     => '2026-03-15T10:00:00.000Z',
        ];
    }

    private function createVariousPayment(mixed $qontoData, string $accountancyCode = '', ?object $account = null, bool $noAccount = false): int
    {
        $reflection = new ReflectionClass(Updater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);
        $reflection->getProperty('account')->setValue($updater, $noAccount ? null : ($account ?? (object) ['id' => 7, 'entity' => 1]));
        $api = new Api();
        $api->db = $this->db;
        $reflection->getProperty('api')->setValue($updater, $api);

        return $updater->createVariousPayment($qontoData, $accountancyCode);
    }

    /** @return string[] Names of the calls made on the stand-ins and the database, in order */
    private function callNames(): array
    {
        return array_column($this->db->calls, 0);
    }

    /** @return array{0:string,1:array<string,mixed>,2:object} The call of PaymentVarious::create() */
    private function createCall(): array
    {
        foreach ($this->db->calls as $call) {
            if ($call[0] === 'create') return $call;
        }
        $this->fail('PaymentVarious::create() was not called');
    }

    /** @return array<string,array{0:mixed}> */
    public static function invalidTransactions(): array
    {
        return [
            'empty string'             => [''],
            'blank string'             => ['   '],
            'array without ID'         => [['side' => 'credit']],
            'array with blank ID'      => [['id' => '  ']],
            'array with non scalar ID' => [['id' => ['x']]],
        ];
    }

    #[DataProvider('invalidTransactions')]
    public function testInvalidTransactionFailsWithoutTouchingAnything(mixed $qontoData): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->createVariousPayment($qontoData));
        $this->assertSame([], $this->db->calls);
    }

    public function testNoBankAccountFailsWithoutTouchingAnything(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->createVariousPayment(self::transaction(), noAccount: true));
        $this->assertSame([], $this->db->calls);
    }

    public function testBankAccountOfAnotherEntityFailsWithoutTouchingAnything(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->createVariousPayment(self::transaction(), account: (object) ['id' => 7, 'entity' => 2]));
        $this->assertSame([], $this->db->calls);
    }

    public function testAccountingModuleWithoutAccountancyCodeFailsWithoutTouchingAnything(): void
    {
        $this->setUpStandIns(accounting: true);

        $this->assertSame(-1, $this->createVariousPayment(self::transaction(), ''));
        $this->assertSame([], $this->db->calls);
    }

    public function testAccountingModuleWithAccountancyCodeCreatesThePaymentWithIt(): void
    {
        $this->setUpStandIns(accounting: true);

        $this->assertSame(12, $this->createVariousPayment(self::transaction(), '627000'));
        $this->assertSame('627000', $this->createCall()[1]['accountancy_code']);
    }

    public function testWithoutAccountingModuleTheAccountancyCodeIsNotRequired(): void
    {
        $this->setUpStandIns();

        $this->assertSame(12, $this->createVariousPayment(self::transaction()));
        $this->assertSame('', $this->createCall()[1]['accountancy_code']);
    }

    public function testAccountingModuleWithTheEmptyOptionOfTheAccountSelectorFailsWithoutTouchingAnything(): void
    {
        // The empty option of the accounting account selector (Form::selectarray()) has the value -1
        $this->setUpStandIns(accounting: true);

        $this->assertSame(-1, $this->createVariousPayment(self::transaction(), '-1'));
        $this->assertSame([], $this->db->calls);
    }

    public function testWithoutAccountingModuleTheEmptyOptionOfTheAccountSelectorIsNoAccountancyCode(): void
    {
        $this->setUpStandIns();

        $this->assertSame(12, $this->createVariousPayment(self::transaction(), '-1'));
        $this->assertSame('', $this->createCall()[1]['accountancy_code']);
    }

    /** @return array<string,array{0:int}> */
    public static function alreadyLinkedResults(): array
    {
        return [
            'linked to a bank line'                 => [5],
            'linked to several bank lines or error' => [-1],
        ];
    }

    #[DataProvider('alreadyLinkedResults')]
    public function testAlreadyLinkedTransactionFailsBeforeTheSqlTransaction(int $linked): void
    {
        $this->setUpStandIns();
        $this->db->linked = $linked;

        $this->assertSame(-1, $this->createVariousPayment(self::transaction()));
        $this->assertSame([['isLinked', self::QONTO_ID, false]], $this->db->calls);
    }

    public function testIdOfATransactionGivenAsAnArrayIsTrimmedBeforeTheLinkCheckAndTheLink(): void
    {
        $this->setUpStandIns();

        $this->assertSame(12, $this->createVariousPayment(self::transaction(['id' => ' ' . self::QONTO_ID . "\n"])));
        $this->assertSame(['isLinked', self::QONTO_ID, false], $this->db->calls[0]);
        $this->assertContains(['insertExtraFields', ['options_qonto_id' => self::QONTO_ID]], $this->db->calls);
    }

    public function testTransactionGivenAsAnArrayIsNotFetchedFromTheApi(): void
    {
        $this->setUpStandIns();

        $this->createVariousPayment(self::transaction());

        $this->assertNotContains('getTransaction', $this->callNames());
    }

    public function testTransactionGivenAsAnIdIsTrimmedThenFetchedFromTheApi(): void
    {
        $this->setUpStandIns();
        $this->db->apiTransaction = self::transaction(['label' => 'FROM API']);

        $this->assertSame(12, $this->createVariousPayment('  ' . self::QONTO_ID . "\n"));
        $this->assertSame(['getTransaction', self::QONTO_ID], $this->db->calls[0]);
        $this->assertSame(['isLinked', self::QONTO_ID, false], $this->db->calls[1]);
        $this->assertSame('FROM API - FA2026-0033', $this->createCall()[1]['label']);
    }

    public function testTransactionThatTheApiCannotReturnFailsBeforeTheSqlTransaction(): void
    {
        $this->setUpStandIns();
        $this->db->apiTransaction = [];

        $this->assertSame(-1, $this->createVariousPayment(self::QONTO_ID));
        $this->assertSame(['getTransaction'], $this->callNames());
    }

    /** @return array<string,array{0:mixed}> */
    public static function unsettledDates(): array
    {
        return [
            'null'       => [null],
            'empty'      => [''],
            'not a date' => ['not a date'],
        ];
    }

    #[DataProvider('unsettledDates')]
    public function testUnsettledTransactionFailsBeforeTheSqlTransaction(mixed $settledAt): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->createVariousPayment(self::transaction(['settled_at' => $settledAt])));
        $this->assertSame(['isLinked'], $this->callNames());
    }

    public function testSuccessCreatesLinksAndCommitsInOneSqlTransaction(): void
    {
        $this->setUpStandIns();

        $this->assertSame(12, $this->createVariousPayment(self::transaction()));
        $this->assertSame(
            ['isLinked', 'begin', 'create', 'fetch', 'insertExtraFields', 'update_conciliation', 'commit'],
            $this->callNames()
        );
    }

    public function testPaymentIsCreatedByTheCurrentUser(): void
    {
        $this->setUpStandIns();

        $this->createVariousPayment(self::transaction());

        $this->assertSame($GLOBALS['user'], $this->createCall()[2]);
    }

    /** @return array<string,array{0:string,1:int}> */
    public static function sides(): array
    {
        return [
            'credit: incoming' => ['credit', 1],
            'debit: outgoing'  => ['debit', 0],
        ];
    }

    #[DataProvider('sides')]
    public function testDirectionIsInSensAndTheAmountIsUnsigned(string $side, int $sens): void
    {
        $this->setUpStandIns();

        $this->createVariousPayment(self::transaction(['side' => $side]));

        $payment = $this->createCall()[1];
        $this->assertSame($sens, $payment['sens']);
        $this->assertSame(12.5, $payment['amount']);
    }

    public function testPaymentTakesItsFieldsFromTheTransactionAndTheAccount(): void
    {
        $this->setUpStandIns();

        $this->createVariousPayment(self::transaction(['operation_type' => 'card']));

        $payment = $this->createCall()[1];
        $this->assertSame(7, $payment['fk_account']);
        $this->assertSame('CABINET LEROY AVOCATS - FA2026-0033', $payment['label']);
        $this->assertSame('FA2026-0033', $payment['num_payment']);
        $this->assertSame(6, $payment['type_payment']);
        $this->assertSame(strtotime('2026-03-15T10:00:00.000Z'), $payment['datev']);
        $this->assertSame(strtotime('2026-03-12T09:12:44.000Z'), $payment['datep']);
    }

    public function testBankLineOfThePaymentIsLinkedToTheTransactionAndReconciledWithItsStatement(): void
    {
        $this->setUpStandIns();

        $this->createVariousPayment(self::transaction());

        $this->assertContains(['fetch', 42], $this->db->calls);
        $this->assertContains(['insertExtraFields', ['options_qonto_id' => self::QONTO_ID]], $this->db->calls);
        $this->assertContains(['update_conciliation', 1, '2026-03'], $this->db->calls);
    }

    /** @return array<string,array{0:int}> */
    public static function failedCreations(): array
    {
        return [
            'error'                          => [-1],
            'zero'                           => [0],
            'missing payment mode (code -7)' => [-7],
        ];
    }

    #[DataProvider('failedCreations')]
    public function testFailedPaymentCreationRollsBackWithoutLinking(int $createResult): void
    {
        $this->setUpStandIns();
        $this->db->createResult = $createResult;

        $this->assertSame(-1, $this->createVariousPayment(self::transaction()));
        $this->assertSame(['isLinked', 'begin', 'create', 'rollback'], $this->callNames());
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function zeroAmounts(): array
    {
        return [
            'zero'    => [['amount' => 0, 'amount_cents' => 0]],
            'missing' => [['amount' => null, 'amount_cents' => null]],
        ];
    }

    #[DataProvider('zeroAmounts')]
    public function testZeroAmountFailsBeforeTheSqlTransaction(array $override): void
    {
        // PaymentVarious::create() would create the payment without a bank line and run its triggers before the rollback
        $this->setUpStandIns();

        $this->assertSame(-1, $this->createVariousPayment(self::transaction($override)));
        $this->assertSame(['isLinked'], $this->callNames());
    }

    public function testFailedLinkRollsBackWithoutCommitting(): void
    {
        $this->setUpStandIns(['fk_account' => 8]);

        $this->assertSame(-1, $this->createVariousPayment(self::transaction()));
        $this->assertSame(['isLinked', 'begin', 'create', 'fetch', 'rollback'], $this->callNames());
    }
}
