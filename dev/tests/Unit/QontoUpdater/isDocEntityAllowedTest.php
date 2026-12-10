<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

if (!class_exists('CommonObject')) {
    /** Stand-in for the Dolibarr base class of the documents: the method only needs the type. */
    class CommonObject {}
}

if (!function_exists('getEntity')) {
    /**
     * Stand-in for the Dolibarr function, with its signature, the same as in QontoAccountTraitTest (the real one
     * cannot be copied as is: it needs the globals $hookmanager and $conf, which the tests do not have). It only gives
     * the entities allowed by the current scope, set by $GLOBALS['entities_test'] (Dolibarr gives a comma list), and
     * only for the bank accounts: any other element gets an empty scope.
     *
     * @param string $element       Current element
     * @param int    $shared        Not used
     * @param mixed  $currentobject Not used
     */
    function getEntity($element, $shared = 1, $currentobject = null)
    {
        return $element === 'bank_account' ? (string) ($GLOBALS['entities_test'] ?? '1') : '';
    }
}

/**
 * QontoUpdater::isDocEntityAllowed(): whether a fetched document belongs to the current entity or to an entity shared
 * with it, reading the entity in the database when the fetch() of the document did not load it.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection.
 */
final class isDocEntityAllowedTest extends TestCase
{
    private object $db;

    protected function setUp(): void
    {
        // Database handler: the row it returns for the entity query (null = no row, false = query error), and the
        // queries it received
        $this->db = new class {
            public object|array|null|false $row = null;
            /** @var string[] */
            public array $queries = [];

            public function prefix(): string
            {
                return 'llx_';
            }

            public function query(string $sql): object|false
            {
                $this->queries[] = $sql;
                return $this->row === false ? false : new stdClass();
            }

            public function fetch_object(object $resql): ?object
            {
                return $this->row === null ? null : (object) $this->row;
            }
        };
        $GLOBALS['conf'] = (object) ['entity' => 1];
        $GLOBALS['entities_test'] = '1';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['conf'], $GLOBALS['entities_test']);
    }

    private function doc(int|string|null $entity, int|string $id = 12, string $table = 'facture'): CommonObject
    {
        $doc = new class extends CommonObject {
            public int|string|null $entity = null;
            public int|string $id = 0;
            public string $table_element = '';
        };
        $doc->entity = $entity;
        $doc->id = $id;
        $doc->table_element = $table;

        return $doc;
    }

    private function allowed(CommonObject $doc, string $element = 'bank_account'): bool
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);

        return $reflection->getMethod('isDocEntityAllowed')->invoke($updater, $doc, $element);
    }

    public function testDocOfTheCurrentEntityIsAllowed(): void
    {
        $this->assertTrue($this->allowed($this->doc(1)));
        $this->assertSame([], $this->db->queries);
    }

    public function testDocOfTheCurrentEntityIsAllowedEvenIfTheScopeDoesNotListIt(): void
    {
        $GLOBALS['entities_test'] = '2,3';

        $this->assertTrue($this->allowed($this->doc(1)));
    }

    public function testEntityGivenAsAStringIsComparedToTheCurrentEntity(): void
    {
        $this->assertTrue($this->allowed($this->doc('1')));
    }

    public function testDocOfASharedEntityIsAllowed(): void
    {
        $GLOBALS['entities_test'] = '1,2,3';

        $this->assertTrue($this->allowed($this->doc(3)));
    }

    public function testDocOfAnotherEntityIsRefused(): void
    {
        $GLOBALS['entities_test'] = '1,2,3';

        $this->assertFalse($this->allowed($this->doc(4)));
    }

    public function testEntityIsNotMatchedAsAPartOfAnotherNumber(): void
    {
        $GLOBALS['entities_test'] = '1,12';

        $this->assertFalse($this->allowed($this->doc(2)));
    }

    public function testTheScopeIsTheOneOfTheElementGiven(): void
    {
        // The stand-in gives an empty scope to every element but the bank accounts
        $GLOBALS['entities_test'] = '1,2';

        $this->assertTrue($this->allowed($this->doc(2), 'bank_account'));
        $this->assertFalse($this->allowed($this->doc(2), 'invoice'));
    }

    public function testMissingEntityIsReadInTheTableOfTheDocument(): void
    {
        $this->db->row = ['entity' => 1];

        $this->assertTrue($this->allowed($this->doc(null, 34, 'tva')));
        $this->assertSame(['SELECT entity FROM llx_tva WHERE rowid = 34'], $this->db->queries);
    }

    public function testEntityReadInTheDatabaseIsCheckedAgainstTheScope(): void
    {
        $this->db->row = ['entity' => 2];
        $this->assertFalse($this->allowed($this->doc(null)));

        $GLOBALS['entities_test'] = '1,2';
        $this->assertTrue($this->allowed($this->doc(null)));
    }

    public function testMissingEntityAndNoRowIsRefused(): void
    {
        $this->db->row = null;

        $this->assertFalse($this->allowed($this->doc(null)));
    }

    public function testMissingEntityAndQueryErrorIsRefused(): void
    {
        $this->db->row = false;

        $this->assertFalse($this->allowed($this->doc(null)));
    }

    public function testMissingEntityAndNullEntityInTheRowIsRefused(): void
    {
        $this->db->row = ['entity' => null];

        $this->assertFalse($this->allowed($this->doc(null)));
    }

    public function testCurrentEntityGivenAsAStringIsComparedToTheDocEntity(): void
    {
        $GLOBALS['conf']->entity = '1';
        $GLOBALS['entities_test'] = '2';

        $this->assertTrue($this->allowed($this->doc(1)));
    }

    public function testMissingEntityIsNotTakenForTheEntityZero(): void
    {
        $GLOBALS['conf']->entity = 0;
        $GLOBALS['entities_test'] = '0';
        $this->db->row = null;

        $this->assertFalse($this->allowed($this->doc(null)));
    }

    public function testEntityZeroOfADocIsNotTakenForTheCurrentEntity(): void
    {
        $this->assertFalse($this->allowed($this->doc(0)));
    }

    public function testEmptyEntityIsRefused(): void
    {
        $this->assertFalse($this->allowed($this->doc('')));
    }

    public function testDocIdIsCastToAnIntegerInTheQuery(): void
    {
        $this->db->row = ['entity' => 1];

        $this->allowed($this->doc(null, '7 OR 1=1'));

        $this->assertSame(['SELECT entity FROM llx_facture WHERE rowid = 7'], $this->db->queries);
    }
}
