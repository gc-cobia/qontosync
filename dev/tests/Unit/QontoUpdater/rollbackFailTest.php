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
 * QontoUpdater::rollbackFail(): roll back the current SQL transaction and fail.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection. The handler is a stand-in
 * made in each test (no shared state) that counts the rollbacks.
 *
 * The logged message is not checked: dol_syslog() is an empty function in the bootstrap, which cannot be replaced.
 */
final class rollbackFailTest extends TestCase
{
    private function makeDb(): object
    {
        return new class {
            public int $rollbacks = 0;

            public function rollback(): void { $this->rollbacks++; }
        };
    }

    private function rollbackFail(object $db, mixed ...$arguments): int
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $db);

        return $reflection->getMethod('rollbackFail')->invoke($updater, ...$arguments);
    }

    public function testFailsWithMinusOneAndRollsBackOnce(): void
    {
        $db = $this->makeDb();

        $this->assertSame(-1, $this->rollbackFail($db));
        $this->assertSame(1, $db->rollbacks);
    }

    public function testFailsWithMinusOneAndRollsBackOnceWithAMessage(): void
    {
        $db = $this->makeDb();

        $this->assertSame(-1, $this->rollbackFail($db, 'Error.'));
        $this->assertSame(1, $db->rollbacks);
    }

    public function testFailsWithMinusOneAndRollsBackOnceWithAMessageAndALevel(): void
    {
        $db = $this->makeDb();

        $this->assertSame(-1, $this->rollbackFail($db, 'Warning.', LOG_WARNING));
        $this->assertSame(1, $db->rollbacks);
    }
}
