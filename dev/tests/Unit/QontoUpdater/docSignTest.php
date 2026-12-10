<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The updater loads these three with dol_include_once() when they are missing, which does not exist here
require_once __DIR__ . '/../../../../lib/qontosync.lib.php';
require_once __DIR__ . '/../../../../class/bankaccount/qontoaccount.trait.php';
require_once __DIR__ . '/../../../../class/reconciliation/qontotransaction.class.php';
// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontoupdater.class.php';

/**
 * QontoUpdater::docSign(): sign turning a signed Qonto amount into the amount imputed on a document of a type.
 */
final class docSignTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function typeProvider(): array
    {
        return [
            'bank line'                => ['bank', 1],
            'customer invoice'         => ['cinv', 1],
            'supplier invoice'         => ['sinv', -1],
            'VAT'                      => ['vat', -1],
            'social contribution'      => ['social', -1],
            'salary'                   => ['salary', -1],
            'expense report'           => ['expense', -1],
        ];
    }

    #[DataProvider('typeProvider')]
    public function testSignOfEachType(string $type, int $expected): void
    {
        $this->assertSame($expected, QontoUpdater::docSign($type));
    }

    /** @return array<string, array{string}> */
    public static function declaredTypeProvider(): array
    {
        $types = (new ReflectionClassConstant(QontoUpdater::class, 'DOC_TYPES'))->getValue();

        return array_map(static fn(string $type): array => [$type], array_combine(array_keys($types), array_keys($types)));
    }

    /** A type added to DOC_TYPES with a missing or wrong sign would be refused by docSign() as an unknown type. */
    #[DataProvider('declaredTypeProvider')]
    public function testEveryDeclaredTypeHasASignOfOneOrMinusOne(string $type): void
    {
        $this->assertContains(QontoUpdater::docSign($type), [1, -1]);
    }

    /** @return array<string, array{string}> */
    public static function unknownTypeProvider(): array
    {
        return [
            'unknown name'  => ['proposal'],
            'empty'         => [''],
            'wrong case'    => ['CINV'],
            'with a space'  => ['cinv '],
        ];
    }

    #[DataProvider('unknownTypeProvider')]
    public function testUnknownTypeGivesZero(string $type): void
    {
        $this->assertSame(0, QontoUpdater::docSign($type));
    }
}
