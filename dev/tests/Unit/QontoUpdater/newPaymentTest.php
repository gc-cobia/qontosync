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
 * QontoUpdater::newPayment(): a new empty payment object of a document type, its class loaded from DOC_TYPES.
 *
 * The method is private and only needs the database handler: the updater is created without its constructor, the
 * handler is set in its private property, and the method is called through reflection.
 *
 * Each test runs in its own process: the method loads the real Dolibarr classes, which must not stay loaded for the
 * other tests. Dolibarr's isModEnabled(), which the invoice classes call when they are loaded and which needs the
 * configuration, is replaced by a function that disables every module.
 */
final class newPaymentTest extends TestCase
{
    private function newPayment(object $db, string $type): object
    {
        $reflection = new ReflectionClass(QontoUpdater::class);
        $updater = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('db')->setValue($updater, $db);

        return (new ReflectionMethod($updater, 'newPayment'))->invoke($updater, $type);
    }

    /** @return array<string, array{string, string}> Type, expected class */
    public static function typeProvider(): array
    {
        return [
            'customer invoice'    => ['cinv', 'Paiement'],
            'supplier invoice'    => ['sinv', 'PaiementFourn'],
            'VAT'                 => ['vat', 'PaymentVAT'],
            'social contribution' => ['social', 'PaymentSocialContribution'],
            'salary'              => ['salary', 'PaymentSalary'],
            'expense report'      => ['expense', 'PaymentExpenseReport'],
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

        $doc = $this->newPayment($db, $type);

        $this->assertInstanceOf($class, $doc);
        $this->assertSame($db, $doc->db);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testClassAlreadyLoadedIsNotLoadedAgain(): void
    {
        // The real file of PaymentVAT would be loaded if the method did not check class_exists(): the stand-in would
        // then clash with the real class
        eval('class CommonObject {} class PaymentVAT extends CommonObject { public $db; public function __construct($db) { $this->db = $db; } }');
        $db = new stdClass();

        $doc = $this->newPayment($db, 'vat');

        $this->assertInstanceOf(PaymentVAT::class, $doc);
        $this->assertSame($db, $doc->db);
        $this->assertFalse(class_exists('Tva', false));
        $this->assertCount(0, array_filter(get_included_files(), static fn(string $f) => str_ends_with($f, '/compta/tva/class/paymentvat.class.php')));
    }
}
