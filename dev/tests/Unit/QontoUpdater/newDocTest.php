<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::newDoc(): a new empty document object of a type, its class loaded from DOC_TYPES.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection.
 *
 * Each test runs in its own process: the method loads the real Dolibarr classes, which must not stay loaded for the
 * other tests. Dolibarr's isModEnabled(), which the invoice classes call when they are loaded and which needs the
 * configuration, is replaced by a function that disables every module.
 */
final class newDocTest extends TestCase
{
    private function newDoc(object $db, string $type): object
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $db);

        return (new ReflectionMethod($updater, 'newDoc'))->invoke($updater, $type);
    }

    /** @return array<string, array{string, string}> Type, expected class */
    public static function typeProvider(): array
    {
        return [
            'customer invoice'    => ['cinv', 'Facture'],
            'supplier invoice'    => ['sinv', 'FactureFournisseur'],
            'VAT'                 => ['vat', 'Tva'],
            'social contribution' => ['social', 'ChargeSociales'],
            'salary'              => ['salary', 'Salary'],
            'expense report'      => ['expense', 'ExpenseReport'],
        ];
    }

    #[DataProvider('typeProvider')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClassIsLoadedAndInstantiatedWithTheDatabaseHandler(string $type, string $class): void
    {
        if (!function_exists('isModEnabled')) {
            function isModEnabled($module) { return false; }
            function getDolGlobalInt($key, $default = 0) { return $default; }
            function getDolGlobalString($key, $default = '') { return $default; }
        }
        eval('abstract class DoliDB {}');
        $db = $this->createStub(DoliDB::class);
        $this->assertFalse(class_exists($class, false));

        $doc = $this->newDoc($db, $type);

        $this->assertInstanceOf($class, $doc);
        $this->assertSame($db, $doc->db);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClassAlreadyLoadedIsNotLoadedAgain(): void
    {
        // The real file of Tva would be loaded if the method did not check class_exists(): the stand-in has no
        // Dolibarr class to extend and would then clash with the real class
        eval('class CommonObject {} class Tva extends CommonObject { public $db; public function __construct($db) { $this->db = $db; } }');
        $db = new stdClass();

        $doc = $this->newDoc($db, 'vat');

        $this->assertInstanceOf(Tva::class, $doc);
        $this->assertSame($db, $doc->db);
        $this->assertFalse(class_exists('PaymentVAT', false));
        $this->assertCount(0, array_filter(get_included_files(), static fn(string $f) => str_ends_with($f, '/compta/tva/class/tva.class.php')));
    }
}
