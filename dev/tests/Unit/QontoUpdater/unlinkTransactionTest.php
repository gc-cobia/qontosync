<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::unlinkTransaction(): remove the Qonto transaction ID from the extrafield of a bank line and reset its
 * reconciliation, in its own SQL transaction.
 *
 * The updater is created without its constructor, and the database handler and the bank account are set in its
 * private properties.
 *
 * Each test runs in its own process (class attribute), where a stand-in of AccountLine is defined (the method does not
 * load the real one when the class exists), as well as getEntity() (only entity 1 is allowed). The stand-in takes its
 * data from the database handler given to the constructor ($db->line: properties set by AccountLine::fetch(), null =
 * the bank line does not exist). The database handler records everything done to it in $db->calls, $db->extrafield is
 * the row returned by the read of the extrafield (null = no row), and $db->failOn makes the n-th query (1 = the
 * extrafield read, 2 = the extrafield update, 3 = the bank update) fail.
 */
#[RunTestsInSeparateProcesses]
final class unlinkTransactionTest extends TestCase
{
    private object $db;

    /**
     * Defines the stand-ins, in the process of the test
     *
     * @param array<string,mixed>|null $line       Properties of the bank line (null = it does not exist)
     * @param array<string,mixed>|null $extrafield Extrafield row of the bank line (null = no row)
     */
    private function setUpStandIns(?array $line = ['fk_account' => 7], int $failOn = 0, ?array $extrafield = ['qonto_id' => 'trx-1']): void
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
                    $this->db->calls[] = ["fetch", $id];
                    if ($this->db->line === null) return 0;
                    foreach ($this->db->line as $key => $value) $this->$key = $value;
                    return 1;
                }
            }
        ');
        $this->db = new class {
            public ?array $line = null;
            public ?object $extrafield = null;
            public int $failOn = 0;
            private int $queries = 0;
            /** @var array<int,array> */
            public array $calls = [];

            public function prefix(): string { return 'llx_'; }
            public function begin(): void { $this->calls[] = ['begin']; }
            public function commit(): void { $this->calls[] = ['commit']; }
            public function rollback(): void { $this->calls[] = ['rollback']; }
            public function query(string $sql): object|bool
            {
                $this->calls[] = ['query', $sql];
                if (++$this->queries === $this->failOn) return false;
                return str_starts_with($sql, 'SELECT') ? (object) ['result' => true] : true;
            }
            public function fetch_object($resql): ?object { return $this->extrafield; }
            public function free($resql): void {}
        };
        $this->db->line = $line;
        $this->db->extrafield = $extrafield === null ? null : (object) $extrafield;
        $this->db->failOn = $failOn;
    }

    private function unlinkTransaction(int $bankLineId = 42, ?object $account = null, bool $noAccount = false): int
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);
        $reflection->getProperty('account')->setValue($updater, $noAccount ? null : ($account ?? (object) ['id' => 7, 'entity' => 1]));

        return $updater->unlinkTransaction($bankLineId);
    }

    /** @return string[] Names of the calls made on the database, in order */
    private function callNames(): array
    {
        return array_column($this->db->calls, 0);
    }

    /** @return string[] SQL queries sent to the database, in order */
    private function queries(): array
    {
        return array_column(array_filter($this->db->calls, fn ($call) => $call[0] === 'query'), 1);
    }

    /** @return array<string,array{0:int}> */
    public static function invalidBankLineIds(): array
    {
        return [
            'zero'     => [0],
            'negative' => [-5],
        ];
    }

    #[DataProvider('invalidBankLineIds')]
    public function testInvalidBankLineIdFailsWithoutTouchingTheDatabase(int $bankLineId): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->unlinkTransaction($bankLineId));
        $this->assertNotContains('begin', $this->callNames());
        $this->assertSame([], $this->queries());
    }

    public function testNoBankAccountFailsWithoutTouchingTheDatabase(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->unlinkTransaction(noAccount: true));
        $this->assertSame([], $this->db->calls);
    }

    public function testBankAccountOfAnotherEntityFailsWithoutTouchingTheDatabase(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->unlinkTransaction(account: (object) ['id' => 7, 'entity' => 2]));
        $this->assertSame([], $this->db->calls);
    }

    public function testMissingBankLineFailsWithoutWriting(): void
    {
        $this->setUpStandIns(null);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertSame(['fetch'], $this->callNames());
    }

    public function testBankLineOfAnotherAccountFailsWithoutWriting(): void
    {
        $this->setUpStandIns(['fk_account' => 8]);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertSame(['fetch'], $this->callNames());
    }

    public function testUnlinkSucceedsInOneCommittedTransaction(): void
    {
        $this->setUpStandIns();

        $this->assertSame(1, $this->unlinkTransaction());
        $this->assertSame(['fetch', 'query', 'begin', 'query', 'query', 'commit'], $this->callNames());
    }

    public function testExtrafieldIsSetToNullForTheBankLine(): void
    {
        $this->setUpStandIns();

        $this->unlinkTransaction(42);

        $this->assertSame('UPDATE llx_bank_extrafields SET qonto_id = NULL WHERE fk_object = 42', $this->queries()[1]);
    }

    public function testReconciliationIsResetForTheBankLineOfTheAccount(): void
    {
        $this->setUpStandIns();

        $this->unlinkTransaction(42);

        $this->assertSame('UPDATE llx_bank SET rappro = 0, num_releve = NULL WHERE rowid = 42 AND fk_account = 7', $this->queries()[2]);
    }

    public function testExtrafieldErrorRollsBackWithoutResettingTheReconciliation(): void
    {
        $this->setUpStandIns(failOn: 2);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertCount(2, $this->queries());
        $this->assertSame(['fetch', 'query', 'begin', 'query', 'rollback'], $this->callNames());
    }

    public function testReconciliationErrorRollsBackWithoutCommitting(): void
    {
        $this->setUpStandIns(failOn: 3);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertSame(['fetch', 'query', 'begin', 'query', 'query', 'rollback'], $this->callNames());
    }

    public function testExtrafieldIsReadForTheBankLine(): void
    {
        $this->setUpStandIns();

        $this->unlinkTransaction(42);

        $this->assertSame('SELECT qonto_id FROM llx_bank_extrafields WHERE fk_object = 42', $this->queries()[0]);
    }

    /** @return array<string,array{0:array<string,mixed>|null}> */
    public static function notLinkedExtrafields(): array
    {
        return [
            'no extrafield row' => [null],
            'null qonto_id'     => [['qonto_id' => null]],
            'empty qonto_id'    => [['qonto_id' => '']],
            'blank qonto_id'    => [['qonto_id' => '  ']],
        ];
    }

    #[DataProvider('notLinkedExtrafields')]
    public function testBankLineNotLinkedToQontoFailsWithoutWriting(?array $extrafield): void
    {
        // A line reconciled by hand, never linked to Qonto, keeps its reconciliation
        $this->setUpStandIns(extrafield: $extrafield);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertSame(['fetch', 'query'], $this->callNames());
    }

    public function testExtrafieldReadErrorFailsWithoutWriting(): void
    {
        $this->setUpStandIns(failOn: 1);

        $this->assertSame(-1, $this->unlinkTransaction());
        $this->assertSame(['fetch', 'query'], $this->callNames());
    }
}
