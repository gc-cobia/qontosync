<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::fetchOwnBankLine(): fetch a bank line and check that it belongs to the current bank account.
 *
 * The method is private: the updater is created without its constructor, the database handler and the bank account
 * are set in its private properties, and the method is called through reflection.
 *
 * Each test runs in its own process (class attribute), where a stand-in of AccountLine is defined (the method does
 * not load the real one when the class exists), as well as getEntity() (only entity 1 is allowed). The stand-in takes
 * its data from the database handler given to the constructor:
 * - $db->line: properties set by AccountLine::fetch() (null = the bank line does not exist);
 * - $db->fetchResult: value returned by AccountLine::fetch() when the line exists (1 by default);
 * - $db->fetched: IDs given to AccountLine::fetch().
 */
#[RunTestsInSeparateProcesses]
final class fetchOwnBankLineTest extends TestCase
{
    private object $db;

    /**
     * Defines the stand-in, in the process of the test
     *
     * @param array<string,mixed>|null $line        Properties of the bank line (null = it does not exist)
     * @param int                      $fetchResult Value returned by fetch() when the line exists
     */
    private function setUpStandIn(?array $line, int $fetchResult = 1): void
    {
        if (!function_exists('getEntity')) {
            /** Stand-in for the Dolibarr function: only entity 1 is in the scope (the real one needs $hookmanager and $conf). */
            function getEntity($element, $shared = 1, $currentobject = null) { return '1'; }
        }
        eval('
            class AccountLine {
                public $db;
                public $fk_account;
                public function __construct($db) { $this->db = $db; }
                public function fetch($id)
                {
                    $this->db->fetched[] = $id;
                    if ($this->db->line === null) return 0;
                    foreach ($this->db->line as $key => $value) $this->$key = $value;
                    return $this->db->fetchResult;
                }
            }
        ');
        $this->db = new class {
            public ?array $line = null;
            public int $fetchResult = 1;
            /** @var array<int,mixed> */
            public array $fetched = [];
        };
        $this->db->line = $line;
        $this->db->fetchResult = $fetchResult;
    }

    private function fetchOwnBankLine(mixed $bankLineId = 42, mixed $accountId = 7, bool $noAccount = false, int $entity = 1): ?object
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);
        $reflection->getProperty('account')->setValue($updater, $noAccount ? null : (object) ['id' => $accountId, 'entity' => $entity]);

        return $reflection->getMethod('fetchOwnBankLine')->invoke($updater, $bankLineId);
    }

    public function testLineOfTheCurrentAccountIsReturned(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $line = $this->fetchOwnBankLine(42, 7);

        $this->assertInstanceOf(AccountLine::class, $line);
        $this->assertSame(7, $line->fk_account);
    }

    public function testLineIsFetchedWithItsId(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $this->fetchOwnBankLine(42, 7);

        $this->assertSame([42], $this->db->fetched);
    }

    public function testAccountIdsAreComparedAsIntegers(): void
    {
        // Dolibarr gives the columns of the database as strings
        $this->setUpStandIn(['fk_account' => '7']);

        $this->assertNotNull($this->fetchOwnBankLine(42, 7));
    }

    public function testAccountIdAsStringIsComparedAsInteger(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $this->assertNotNull($this->fetchOwnBankLine(42, '7'));
    }

    public function testMissingLineGivesNull(): void
    {
        $this->setUpStandIn(null);

        $this->assertNull($this->fetchOwnBankLine());
    }

    public function testFetchErrorGivesNull(): void
    {
        // fetch() returns -1 on SQL error, even if the properties are set
        $this->setUpStandIn(['fk_account' => 7], -1);

        $this->assertNull($this->fetchOwnBankLine(42, 7));
    }

    public function testFetchReturningZeroGivesNull(): void
    {
        // fetch() returns 0 when nothing is found: the account must not be what makes the call fail
        $this->setUpStandIn(['fk_account' => 7], 0);

        $this->assertNull($this->fetchOwnBankLine(42, 7));
    }

    public function testInvalidLineIdGivesNullWithoutFetching(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $this->assertNull($this->fetchOwnBankLine(0, 7));
        $this->assertNull($this->fetchOwnBankLine(-5, 7));
        $this->assertSame([], $this->db->fetched);
    }

    public function testNoAccountGivesNullWithoutFetching(): void
    {
        $this->setUpStandIn(['fk_account' => 0]);

        $this->assertNull($this->fetchOwnBankLine(42, 0));
        $this->assertSame([], $this->db->fetched);
    }

    public function testNullAccountGivesNullWithoutFetching(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $this->assertNull($this->fetchOwnBankLine(42, 7, true));
        $this->assertSame([], $this->db->fetched);
    }

    public function testAccountOfAnotherEntityGivesNullWithoutFetching(): void
    {
        $this->setUpStandIn(['fk_account' => 7]);

        $this->assertNull($this->fetchOwnBankLine(42, 7, false, 2));
        $this->assertSame([], $this->db->fetched);
    }

    public function testLineOfAnotherAccountGivesNull(): void
    {
        $this->setUpStandIn(['fk_account' => 8]);

        $this->assertNull($this->fetchOwnBankLine(42, 7));
    }

    public function testLineWithoutAccountGivesNull(): void
    {
        $this->setUpStandIn(['fk_account' => null]);

        $this->assertNull($this->fetchOwnBankLine(42, 7));
    }
}
