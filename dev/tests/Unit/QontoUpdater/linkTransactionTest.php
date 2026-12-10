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
 * QontoUpdater::linkTransaction(): store a Qonto transaction ID in the extrafield of a bank line and mark the line as
 * reconciled with its statement reference.
 *
 * The method is private: the updater is created without its constructor, the database handler and the bank account
 * are set in its private properties, and the method is called through reflection.
 *
 * Each test runs in its own process (class attribute), where stand-ins of AccountLine and ExtraFields are defined
 * (the method does not load the real ones when the classes exist), as well as getEntity() (only entity 1 is allowed).
 * The stand-ins take their data from the database
 * handler given to the constructor, and record what the method does to it in $db->calls:
 * - $db->line: properties set by AccountLine::fetch() (null = the bank line does not exist);
 * - $db->row: what fetch_object() returns for the extrafield read (false = no row);
 * - $db->results: result of each save step ('insert', 'update', 'conciliation'), 1 by default.
 */
#[RunTestsInSeparateProcesses]
final class linkTransactionTest extends TestCase
{
    private object $db;

    /**
     * Defines the stand-ins and the globals, in the process of the test
     *
     * @param array<string,mixed>|null $line Properties of the bank line (null = it does not exist)
     */
    private function setUpStandIns(?array $line = ['fk_account' => 7], object|false $row = false, bool $readFails = false): void
    {
        if (!function_exists('getEntity')) {
            /** Stand-in for the Dolibarr function: only entity 1 is in the scope (the real one needs $hookmanager and $conf). */
            function getEntity($element, $shared = 1, $currentobject = null) { return '1'; }
        }
        eval('
            class AccountLine {
                public $db;
                public $error = "";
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
                public function fetch_optionals() { $this->db->calls[] = ["fetch_optionals"]; }
                public function insertExtraFields()
                {
                    $this->db->calls[] = ["insertExtraFields", $this->array_options];
                    $this->error = "insert failed";
                    return $this->db->results["insert"] ?? 1;
                }
                public function updateExtraField($key)
                {
                    $this->db->calls[] = ["updateExtraField", $key, $this->array_options];
                    $this->error = "update failed";
                    return $this->db->results["update"] ?? 1;
                }
                public function update_conciliation($user, $cat, $conciliated = 0)
                {
                    $this->db->calls[] = ["update_conciliation", $user, $cat, $conciliated, $this->num_releve];
                    $this->error = "conciliation failed";
                    return $this->db->results["conciliation"] ?? 1;
                }
            }
            class ExtraFields {
                public $db;
                public function __construct($db) { $this->db = $db; }
                public function fetch_name_optionals_label($table) { $this->db->calls[] = ["fetch_name_optionals_label", $table]; }
            }
        ');
        $this->db = new class {
            public ?array $line = null;
            public object|false $row = false;
            public bool $readFails = false;
            public int $transaction_opened = 1;
            /** @var array<string,int> */
            public array $results = [];
            /** @var array<int,array> */
            public array $calls = [];

            public function prefix(): string { return 'llx_'; }
            public function query(string $sql): object|false
            {
                $this->calls[] = ['query', $sql];
                return $this->readFails ? false : (object) ['result' => true];
            }
            public function fetch_object($resql): object|false { return $this->row; }
            public function free($resql): void {}
            public function lasterrno(): string { return 'DB_ERROR_TEST'; }
        };
        $this->db->line = $line;
        $this->db->row = $row;
        $this->db->readFails = $readFails;
        $GLOBALS['user'] = (object) ['id' => 3];
    }

    private function linkTransaction(
        mixed $bankLineId = 42,
        mixed $qontoId = 'trx-1',
        mixed $refReleve = '2026-01',
        ?object $account = null,
        bool $noAccount = false
    ): int {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);
        $reflection->getProperty('account')->setValue($updater, $noAccount ? null : ($account ?? (object) ['id' => 7, 'entity' => 1]));

        return $reflection->getMethod('linkTransaction')->invoke($updater, $bankLineId, $qontoId, $refReleve);
    }

    /** @return string[] Names of the calls made on the stand-ins and the database, in order */
    private function callNames(): array
    {
        return array_column($this->db->calls, 0);
    }

    /** @return array<string,array{0:mixed,1:mixed,2:mixed}> */
    public static function emptyParameters(): array
    {
        return [
            'empty bank line ID' => [0, 'trx-1', '2026-01'],
            'empty Qonto ID'     => [42, '', '2026-01'],
            'empty statement'    => [42, 'trx-1', ''],
        ];
    }

    #[DataProvider('emptyParameters')]
    public function testEmptyParameterFailsWithoutTouchingTheDatabase(mixed $bankLineId, mixed $qontoId, mixed $refReleve): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->linkTransaction($bankLineId, $qontoId, $refReleve));
        $this->assertSame([], $this->db->calls);
    }

    public function testNoOpenTransactionFailsWithoutTouchingTheDatabase(): void
    {
        $this->setUpStandIns();
        $this->db->transaction_opened = 0;

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertSame([], $this->db->calls);
    }

    public function testNoBankAccountFailsWithoutTouchingTheDatabase(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->linkTransaction(noAccount: true));
        $this->assertSame([], $this->db->calls);
    }

    public function testBankAccountOfAnotherEntityFailsWithoutTouchingTheDatabase(): void
    {
        $this->setUpStandIns();

        $this->assertSame(-1, $this->linkTransaction(account: (object) ['id' => 7, 'entity' => 2]));
        $this->assertSame([], $this->db->calls);
    }

    public function testMissingBankLineFails(): void
    {
        $this->setUpStandIns(null);

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertSame(['fetch'], $this->callNames());
    }

    public function testBankLineOfAnotherAccountFails(): void
    {
        $this->setUpStandIns(['fk_account' => 8]);

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertSame(['fetch'], $this->callNames());
    }

    public function testExtrafieldReadErrorFails(): void
    {
        $this->setUpStandIns(readFails: true);

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertNotContains('insertExtraFields', $this->callNames());
        $this->assertNotContains('updateExtraField', $this->callNames());
        $this->assertNotContains('update_conciliation', $this->callNames());
    }

    public function testAlreadyLinkedLineFailsWithoutSaving(): void
    {
        $this->setUpStandIns(row: (object) ['qonto_id' => 'other-trx']);

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertNotContains('insertExtraFields', $this->callNames());
        $this->assertNotContains('updateExtraField', $this->callNames());
        $this->assertNotContains('update_conciliation', $this->callNames());
    }

    public function testBlankQontoIdInTheRowIsNotALink(): void
    {
        $this->setUpStandIns(row: (object) ['qonto_id' => '  ']);

        $this->assertSame(1, $this->linkTransaction());
        $this->assertContains('updateExtraField', $this->callNames());
    }

    public function testMissingRowInsertsTheExtrafield(): void
    {
        $this->setUpStandIns(row: false);

        $this->assertSame(1, $this->linkTransaction());
        $this->assertContains('insertExtraFields', $this->callNames());
        $this->assertNotContains('updateExtraField', $this->callNames());
    }

    public function testExistingUnlinkedRowUpdatesTheExtrafield(): void
    {
        $this->setUpStandIns(row: (object) ['qonto_id' => null]);

        $this->assertSame(1, $this->linkTransaction());
        $this->assertContains('updateExtraField', $this->callNames());
        $this->assertNotContains('insertExtraFields', $this->callNames());
    }

    public function testQontoIdIsAssignedToTheExtrafield(): void
    {
        $this->setUpStandIns(row: false);

        $this->linkTransaction(42, 'trx-9');

        $insert = array_values(array_filter($this->db->calls, fn ($call) => $call[0] === 'insertExtraFields'));
        $this->assertSame(['options_qonto_id' => 'trx-9'], $insert[0][1]);
    }

    public function testUpdateTargetsTheQontoIdExtrafield(): void
    {
        $this->setUpStandIns(row: (object) ['qonto_id' => '']);

        $this->linkTransaction(42, 'trx-9');

        $update = array_values(array_filter($this->db->calls, fn ($call) => $call[0] === 'updateExtraField'));
        $this->assertSame('qonto_id', $update[0][1]);
        $this->assertSame(['options_qonto_id' => 'trx-9'], $update[0][2]);
    }

    public function testStatementIsReconciledWithTheCurrentUser(): void
    {
        $this->setUpStandIns();

        $this->assertSame(1, $this->linkTransaction(42, 'trx-1', '2026-03'));

        $conciliation = array_values(array_filter($this->db->calls, fn ($call) => $call[0] === 'update_conciliation'));
        $this->assertCount(1, $conciliation);
        $this->assertSame($GLOBALS['user'], $conciliation[0][1]);
        $this->assertNull($conciliation[0][2]);
        $this->assertSame(1, $conciliation[0][3]);
        $this->assertSame('2026-03', $conciliation[0][4]);
    }

    public function testExtrafieldsAreLoadedBeforeTheyAreSaved(): void
    {
        $this->setUpStandIns();

        $this->linkTransaction();

        $this->assertSame(
            ['fetch', 'fetch_name_optionals_label', 'fetch_optionals', 'query', 'insertExtraFields', 'update_conciliation'],
            $this->callNames()
        );
        $this->assertSame(['fetch_name_optionals_label', 'bank'], $this->db->calls[1]);
    }

    public function testInsertErrorFailsWithoutReconciling(): void
    {
        $this->setUpStandIns(row: false);
        $this->db->results['insert'] = -1;

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertNotContains('update_conciliation', $this->callNames());
    }

    public function testUpdateErrorFailsWithoutReconciling(): void
    {
        $this->setUpStandIns(row: (object) ['qonto_id' => '']);
        $this->db->results['update'] = -1;

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertNotContains('update_conciliation', $this->callNames());
    }

    public function testInsertErrorIsNotFollowedByAnUpdate(): void
    {
        $this->setUpStandIns(row: false);
        $this->db->results['insert'] = -1;

        $this->linkTransaction();

        $this->assertNotContains('updateExtraField', $this->callNames());
    }

    public function testReconciliationErrorFails(): void
    {
        $this->setUpStandIns();
        $this->db->results['conciliation'] = -1;

        $this->assertSame(-1, $this->linkTransaction());
        $this->assertContains('update_conciliation', $this->callNames());
    }
}
