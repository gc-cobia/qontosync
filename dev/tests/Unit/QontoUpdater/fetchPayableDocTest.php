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
 * QontoUpdater::fetchPayableDoc(): fetch a document to pay and refuse it when it is missing, in another entity, already
 * paid, or not in its payable status.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection.
 *
 * Each test runs in its own process (class attributes), where stand-ins of the six Dolibarr document classes are defined (the method does
 * not load the real ones when the class exists). A stand-in takes its data from the database handler given to its
 * constructor: $db->doc is the array of properties that fetch() sets (null = the document does not exist), $db->fetched
 * receives the IDs given to fetch().
 */
#[RunTestsInSeparateProcesses]
final class fetchPayableDocTest extends TestCase
{
    private object $db;

    /** Defines the stand-ins and the globals, in the process of the test */
    private function setUpStandIns(array|null $doc): void
    {
        if (!function_exists('getEntity')) {
            /** Stand-in for the Dolibarr function: no shared entity (the real one needs $hookmanager and $conf). */
            function getEntity($element, $shared = 1, $currentobject = null) { return ''; }
        }
        eval('
            class CommonObject {
                public $db;
                public $error = "";
                public $entity;
                public $paye;
                public $paid;
                public $status;
                public function __construct($db) { $this->db = $db; }
                public function fetch($id)
                {
                    $this->db->fetched[] = $id;
                    if ($this->db->doc === null) {
                        $this->error = "not found";
                        return $this->db->fetchResult;
                    }
                    foreach ($this->db->doc as $key => $value) $this->$key = $value;
                    return 1;
                }
            }
            class Facture extends CommonObject { const STATUS_VALIDATED = 1; }
            class FactureFournisseur extends CommonObject { const STATUS_VALIDATED = 1; }
            class Tva extends CommonObject {}
            class ChargeSociales extends CommonObject {}
            class Salary extends CommonObject {}
            class ExpenseReport extends CommonObject { const STATUS_APPROVED = 5; }
        ');
        $this->db = new class {
            public ?array $doc = null;
            public int $fetchResult = -1;
            /** @var int[] */
            public array $fetched = [];
        };
        $this->db->doc = $doc;
        $GLOBALS['conf'] = (object) ['entity' => 1];
    }

    private function fetchPayableDoc(string $type, int $id = 12): ?object
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $this->db);

        return $reflection->getMethod('fetchPayableDoc')->invoke($updater, $type, $id);
    }

    /** @return array<string, array{string, string, array<string, mixed>}> Type, expected class, payable document */
    public static function typeProvider(): array
    {
        return [
            'customer invoice'    => ['cinv', 'Facture', ['entity' => 1, 'paye' => 0, 'status' => 1]],
            'supplier invoice'    => ['sinv', 'FactureFournisseur', ['entity' => 1, 'paye' => 0, 'status' => 1]],
            'VAT'                 => ['vat', 'Tva', ['entity' => 1, 'paye' => 0]],
            'social contribution' => ['social', 'ChargeSociales', ['entity' => 1, 'paye' => 0]],
            'salary'              => ['salary', 'Salary', ['entity' => 1, 'paye' => 0]],
            'expense report'      => ['expense', 'ExpenseReport', ['entity' => 1, 'paid' => 0, 'status' => 5]],
        ];
    }

    #[DataProvider('typeProvider')]
    public function testPayableDocIsReturned(string $type, string $class, array $doc): void
    {
        $this->setUpStandIns($doc);

        $result = $this->fetchPayableDoc($type);

        $this->assertInstanceOf($class, $result);
        $this->assertSame($this->db, $result->db);
        $this->assertSame($doc['entity'], $result->entity);
    }

    #[DataProvider('typeWithoutDocClassProvider')]
    public function testTypeWithoutDocClassIsRefused(string $type): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 0, 'status' => 1]);

        $this->assertNull($this->fetchPayableDoc($type));
        $this->assertSame([], $this->db->fetched);
    }

    /** @return array<string, array{string}> */
    public static function typeWithoutDocClassProvider(): array
    {
        return [
            'bank'    => ['bank'],
            'unknown' => ['unknown'],
        ];
    }

    public function testDocIdIsGivenToTheFetch(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 0, 'status' => 1]);

        $this->fetchPayableDoc('cinv', 7);

        $this->assertSame([7], $this->db->fetched);
    }

    #[DataProvider('typeProvider')]
    public function testMissingDocIsRefused(string $type, string $class, array $doc): void
    {
        $this->setUpStandIns(null);
        $this->db->fetchResult = 0;

        $this->assertNull($this->fetchPayableDoc($type));
    }

    public function testFetchErrorIsRefused(): void
    {
        $this->setUpStandIns(null);
        $this->db->fetchResult = -1;

        $this->assertNull($this->fetchPayableDoc('vat'));
    }

    public function testDocOfAnotherEntityIsRefused(): void
    {
        $this->setUpStandIns(['entity' => 2, 'paye' => 0, 'status' => 1]);

        $this->assertNull($this->fetchPayableDoc('cinv'));
    }

    public function testDocOfAnotherEntityIsRefusedWhateverItsStatus(): void
    {
        $this->setUpStandIns(['entity' => 2, 'paid' => 0, 'status' => 5]);

        $this->assertNull($this->fetchPayableDoc('expense'));
    }

    public function testPaidDocIsRefused(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 1, 'status' => 1]);

        $this->assertNull($this->fetchPayableDoc('cinv'));
    }

    public function testPaidFlagGivenAsAStringIsRefused(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => '1']);

        $this->assertNull($this->fetchPayableDoc('vat'));
    }

    public function testPaidFlagOtherThanZeroIsRefused(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 2]);

        $this->assertNull($this->fetchPayableDoc('vat'));
    }

    public function testPaidExpenseReportIsRefused(): void
    {
        // The paid flag of an expense report is 'paid', not 'paye'
        $this->setUpStandIns(['entity' => 1, 'paid' => 1, 'status' => 5]);

        $this->assertNull($this->fetchPayableDoc('expense'));
    }

    public function testExpenseReportIgnoresThePaidFlagOfTheOtherTypes(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 1, 'paid' => 0, 'status' => 5]);

        $this->assertInstanceOf(ExpenseReport::class, $this->fetchPayableDoc('expense'));
    }

    /** @return array<string, array{int}> */
    public static function notApprovedStatusProvider(): array
    {
        return [
            'draft'     => [0],
            'validated' => [2],
            'canceled'  => [4],
            'closed'    => [6],
            'refused'   => [99],
        ];
    }

    #[DataProvider('notApprovedStatusProvider')]
    public function testExpenseReportNotApprovedIsRefused(int $status): void
    {
        $this->setUpStandIns(['entity' => 1, 'paid' => 0, 'status' => $status]);

        $this->assertNull($this->fetchPayableDoc('expense'));
    }

    public function testExpenseReportStatusGivenAsAStringIsComparedAsAnInteger(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paid' => 0, 'status' => '5']);

        $this->assertInstanceOf(ExpenseReport::class, $this->fetchPayableDoc('expense'));
    }

    /** @return array<string, array{string, int}> Type, status */
    public static function notValidatedInvoiceProvider(): array
    {
        return [
            'customer invoice draft'      => ['cinv', 0],
            'customer invoice closed'     => ['cinv', 2],
            'customer invoice abandoned'  => ['cinv', 3],
            'supplier invoice draft'      => ['sinv', 0],
            'supplier invoice closed'     => ['sinv', 2],
            'supplier invoice abandoned'  => ['sinv', 3],
        ];
    }

    #[DataProvider('notValidatedInvoiceProvider')]
    public function testInvoiceNotValidatedIsRefused(string $type, int $status): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 0, 'status' => $status]);

        $this->assertNull($this->fetchPayableDoc($type));
    }

    public function testStatusIsNotCheckedForATypeWithoutPayableStatus(): void
    {
        $this->setUpStandIns(['entity' => 1, 'paye' => 0, 'status' => 0]);

        $this->assertInstanceOf(Tva::class, $this->fetchPayableDoc('vat'));
    }
}
