<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QontoSync\AccountTrait;

// The trait under test, from the working tree
require_once __DIR__ . '/../../../../class/bankaccount/account.trait.php';

if (!class_exists('Account')) {
    /**
     * Stand-in for the Dolibarr bank account: only what the trait reads (id, entity, fetch()).
     * It keeps no state of its own: fetch() reads its data from the database handler it is given,
     * which the test owns.
     */
    class Account
    {
        public int|string|null $id = 0;
        public int|string|null $entity = null;

        public function __construct(public mixed $db = null) {}

        public function fetch(int $id): int
        {
            $this->db->fetched++;
            if ($this->db->forcedResult !== null) {
                return $this->db->forcedResult;
            }
            if (!isset($this->db->rows[$id])) {
                return 0;
            }
            $this->id = $id;
            $this->entity = $this->db->rows[$id];
            return 1;
        }
    }
}

if (!function_exists('getEntity')) {
    /**
     * Stand-in for the Dolibarr function, with its signature. It cannot be copied as is: the real one needs the global
     * $hookmanager (it loads the HookManager class and runs the hookGetEntity hooks) and $conf, which the tests do not
     * have. It only gives the entities allowed by the current scope, set by $GLOBALS['entities_test'] (Dolibarr gives
     * a comma list), and only for the bank accounts: any other element gets an empty scope, so a trait that asks
     * for another element allows no entity at all.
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
 * AccountTrait: loading of the bank account and check of its entity scope.
 */
final class AccountTraitTest extends TestCase
{
    private object $host;
    private object $db;

    protected function setUp(): void
    {
        // Database handler of the host: the accounts it knows (ID => entity), and what the test observes
        $this->db = new class {
            /** @var array<int, int> */
            public array $rows = [5 => 1, 7 => 2];
            public int $fetched = 0;
            public ?int $forcedResult = null;
        };
        $GLOBALS['entities_test'] = '1';

        // Host class: gives the trait its $db and opens its protected methods
        $this->host = new class($this->db) {
            use AccountTrait;

            public mixed $db = null;

            public function __construct(mixed $db)
            {
                $this->db = $db;
            }

            public function init(mixed $accountOrId): bool
            {
                return $this->initAccount($accountOrId);
            }

            public function allowed(): bool
            {
                return $this->isAccountAllowed();
            }

            public function account(): ?Account
            {
                return $this->account;
            }

            public function setAccount(?Account $account): void
            {
                $this->account = $account;
            }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['entities_test']);
    }

    private function account(int|string|null $id, int|string|null $entity = 1): Account
    {
        $account = new Account();
        $account->id = $id;
        $account->entity = $entity;

        return $account;
    }

    // ---- initAccount() ------------------------------------------------------

    public function testAnAccountObjectOfAnotherEntityIsNotCheckedByInitAccount(): void
    {
        // Documented: an Account object is only checked for id > 0; isAccountAllowed() enforces the entity scope
        $account = $this->account(7, 2); // entity 2, scope is 1

        $this->assertTrue($this->host->init($account));
        $this->assertSame($account, $this->host->account());
    }

    /** @return array<string, array{mixed}> */
    public static function notNumericObjectIds(): array
    {
        return ['text' => ['abc'], 'empty string' => [''], 'null' => [null], 'zero string' => ['0']];
    }

    #[DataProvider('notNumericObjectIds')]
    public function testAnAccountObjectWithANonNumericIdIsRefused(mixed $id): void
    {
        // In PHP 8, 'abc' > 0 is true (string comparison): the id is read as an integer
        $this->assertFalse($this->host->init($this->account($id)));
        $this->assertNull($this->host->account());
    }

    public function testAnAccountObjectWithAnIdAsAStringIsKept(): void
    {
        // The database gives ids as strings
        $account = $this->account('5');

        $this->assertTrue($this->host->init($account));
        $this->assertSame($account, $this->host->account());
    }

    public function testAnAccountObjectWithAnIdIsKeptAsIs(): void
    {
        $account = $this->account(5);

        $this->assertTrue($this->host->init($account));
        $this->assertSame($account, $this->host->account());
        $this->assertSame(0, $this->db->fetched, 'an object is not fetched again');
    }

    /** @return array<string, array{int}> */
    public static function invalidObjectIds(): array
    {
        return ['zero' => [0], 'negative' => [-3]];
    }

    #[DataProvider('invalidObjectIds')]
    public function testAnAccountObjectWithoutAValidIdIsRefused(int $id): void
    {
        $this->assertFalse($this->host->init($this->account($id)));
        $this->assertNull($this->host->account());
    }

    public function testAnIdLoadsTheAccount(): void
    {
        $this->assertTrue($this->host->init(5));
        $this->assertInstanceOf(Account::class, $this->host->account());
        $this->assertSame(5, $this->host->account()->id);
        $this->assertSame(1, $this->db->fetched);
    }

    public function testTheAccountIsGivenTheDatabaseHandlerOfTheHost(): void
    {
        $this->host->init(5);

        $this->assertSame($this->db, $this->host->account()->db);
    }

    public function testAnyPositiveResultOfFetchIsALoad(): void
    {
        // The trait reads `fetch() > 0` as a success
        $this->db->forcedResult = 2;

        $this->assertTrue($this->host->init(5));
        $this->assertInstanceOf(Account::class, $this->host->account());
    }

    public function testAnUnknownIdIsRefused(): void
    {
        $this->assertFalse($this->host->init(99));
        $this->assertNull($this->host->account());
        $this->assertSame(1, $this->db->fetched);
    }

    public function testADatabaseErrorIsRefused(): void
    {
        $this->db->forcedResult = -1;

        $this->assertFalse($this->host->init(5));
        $this->assertNull($this->host->account());
    }

    /** @return array<string, array{mixed}> */
    public static function notAnId(): array
    {
        return [
            'zero' => [0], 'negative' => [-5], 'null' => [null], 'empty string' => [''], 'text' => ['abc'], 'zero string' => ['0'],
            // The parameter is Account|int|null: only an int is an ID, whatever (int) would make of the value
            'numeric string' => ['7'], 'number then text' => ['5abc'], 'float' => [5.9], 'float string' => ['5.9'],
            'exponent string' => ['1e3'], 'true' => [true], 'array' => [[1]],
        ];
    }

    #[DataProvider('notAnId')]
    public function testSomethingThatIsNoIdIsRefusedWithoutReadingTheDatabase(mixed $value): void
    {
        $this->assertFalse($this->host->init($value));
        $this->assertNull($this->host->account());
        $this->assertSame(0, $this->db->fetched);
    }

    public function testAFailedLoadForgetsThePreviousAccount(): void
    {
        $this->host->init(5);
        $this->assertNotNull($this->host->account());

        $this->assertFalse($this->host->init(99));
        $this->assertNull($this->host->account());
    }

    // ---- isAccountAllowed() -------------------------------------------------

    public function testAnAccountOfTheCurrentEntityIsAllowed(): void
    {
        $account = $this->account(5, 1);
        $this->host->setAccount($account);

        $this->assertTrue($this->host->allowed());
        $this->assertSame($account, $this->host->account());
    }

    public function testTheScopeIsTheOneOfTheBankAccounts(): void
    {
        // Documented: "within getEntity('bank_account')"
        $this->host->setAccount($this->account(5, 1));

        $this->assertTrue($this->host->allowed());
    }

    public function testAnAccountOfAnotherEntityIsRefusedAndForgotten(): void
    {
        $this->host->setAccount($this->account(7, 2));

        $this->assertFalse($this->host->allowed());
        $this->assertNull($this->host->account());
    }

    public function testEveryEntityOfTheScopeIsAllowed(): void
    {
        $GLOBALS['entities_test'] = '1,2,3';

        foreach ([1, 2, 3] as $entity) {
            $this->host->setAccount($this->account(5, $entity));
            $this->assertTrue($this->host->allowed(), 'entity ' . $entity);
        }

        $this->host->setAccount($this->account(5, 4));
        $this->assertFalse($this->host->allowed());
    }

    public function testAnEntityAsAStringIsAllowedWhenInTheScope(): void
    {
        // The database gives the entity as a string
        $GLOBALS['entities_test'] = '1,2';
        $this->host->setAccount($this->account(5, '2'));

        $this->assertTrue($this->host->allowed());
    }

    /** @return array<string, array{int|string|null}> */
    public static function entitiesOutOfTheScope(): array
    {
        return ['null' => [null], 'zero' => [0], 'zero string' => ['0'], 'empty string' => [''], 'text' => ['abc']];
    }

    #[DataProvider('entitiesOutOfTheScope')]
    public function testAnEntityThatIsNoneOfTheScopeIsRefused(int|string|null $entity): void
    {
        $this->host->setAccount($this->account(5, $entity)); // scope is '1'

        $this->assertFalse($this->host->allowed());
        $this->assertNull($this->host->account());
    }

    public function testTheEntityIsMatchedWholeNotAsAPartOfAnotherOne(): void
    {
        $GLOBALS['entities_test'] = '11,21';
        $this->host->setAccount($this->account(5, 1));

        $this->assertFalse($this->host->allowed());
    }

    #[DataProvider('invalidObjectIds')]
    public function testAnAccountWithoutAValidIdIsForgotten(int $id): void
    {
        // Documented: "Clears $this->account to null if no valid account is loaded or if access is denied"
        $this->host->setAccount($this->account($id, 1));

        $this->host->allowed();

        $this->assertNull($this->host->account());
    }

    #[DataProvider('notNumericObjectIds')]
    public function testAnAccountWithANonNumericIdIsRefusedAndForgotten(mixed $id): void
    {
        // In PHP 8, 'abc' <= 0 is false (string comparison): the id is read as an integer
        $this->host->setAccount($this->account($id, 1));

        $this->assertFalse($this->host->allowed());
        $this->assertNull($this->host->account());
    }

    public function testAnAccountWithAnIdAsAStringIsAllowed(): void
    {
        $this->host->setAccount($this->account('5', 1));

        $this->assertTrue($this->host->allowed());
    }

    public function testNoAccountIsRefused(): void
    {
        $this->assertFalse($this->host->allowed());
    }

    #[DataProvider('invalidObjectIds')]
    public function testAnAccountWithoutAValidIdIsRefused(int $id): void
    {
        $this->host->setAccount($this->account($id, 1));

        $this->assertFalse($this->host->allowed());
    }

    public function testTheEntityOfAnAccountLoadedFromAnIdIsChecked(): void
    {
        $this->host->init(7); // entity 2, scope 1

        $this->assertFalse($this->host->allowed());
        $this->assertNull($this->host->account());
    }
}
