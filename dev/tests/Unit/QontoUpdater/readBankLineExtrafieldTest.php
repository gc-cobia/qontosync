<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::readBankLineExtrafield(): read the Qonto ID extrafield row of a bank line.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection. The handler is a stand-in
 * made in each test (no shared state): it records the queries, the freed results, and returns the rows it was given.
 */
final class readBankLineExtrafieldTest extends TestCase
{
    /**
     * @param object|false|null $row     What fetch_object() returns (false/null = no row)
     * @param bool              $failure Whether query() fails
     */
    private function makeDb(object|false|null $row = null, bool $failure = false): object
    {
        return new class ($row, $failure) {
            /** @var string[] */
            public array $queries = [];
            public int $fetched = 0;
            /** @var mixed[] */
            public array $freed = [];

            public function __construct(private object|false|null $row, private bool $failure) {}

            public function prefix(): string { return 'llx_'; }

            public function query(string $sql): object|false
            {
                $this->queries[] = $sql;
                return $this->failure ? false : (object) ['result' => true];
            }

            public function lasterror(): string { return 'boom'; }

            public function fetch_object($resql): object|false|null
            {
                $this->fetched++;
                return $this->row;
            }

            public function free($resql): void { $this->freed[] = $resql; }
        };
    }

    private function readBankLineExtrafield(object $db, int $bankLineId = 42): object|false|null
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $db);

        return $reflection->getMethod('readBankLineExtrafield')->invoke($updater, $bankLineId);
    }

    public function testRowIsReturned(): void
    {
        $row = (object) ['qonto_id' => 'trx-1'];
        $db = $this->makeDb($row);

        $this->assertSame($row, $this->readBankLineExtrafield($db));
    }

    public function testRowWithEmptyQontoIdIsReturned(): void
    {
        // The row exists but is not linked: it is up to the caller to look at the value
        $row = (object) ['qonto_id' => null];
        $db = $this->makeDb($row);

        $this->assertSame($row, $this->readBankLineExtrafield($db));
    }

    public function testMissingRowGivesNull(): void
    {
        $this->assertNull($this->readBankLineExtrafield($this->makeDb(false)));
    }

    public function testMissingRowGivenAsNullGivesNull(): void
    {
        $this->assertNull($this->readBankLineExtrafield($this->makeDb(null)));
    }

    public function testQueryErrorGivesFalse(): void
    {
        $db = $this->makeDb(null, true);

        $this->assertFalse($this->readBankLineExtrafield($db));
        $this->assertSame(0, $db->fetched);
        $this->assertSame([], $db->freed);
    }

    public function testQueryReadsTheBankLineWithTablePrefixAndNoLock(): void
    {
        $db = $this->makeDb();

        $this->readBankLineExtrafield($db, 42);

        $this->assertSame(['SELECT qonto_id FROM llx_bank_extrafields WHERE fk_object = 42'], $db->queries);
    }

    public function testResultIsFreedAfterTheRead(): void
    {
        $db = $this->makeDb((object) ['qonto_id' => 'trx-1']);

        $this->readBankLineExtrafield($db);

        $this->assertSame(1, $db->fetched);
        $this->assertCount(1, $db->freed);
    }

    public function testResultIsFreedWhenThereIsNoRow(): void
    {
        $db = $this->makeDb(false);

        $this->readBankLineExtrafield($db);

        $this->assertCount(1, $db->freed);
    }
}
