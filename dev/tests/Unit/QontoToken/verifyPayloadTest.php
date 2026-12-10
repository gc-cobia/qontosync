<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontotoken.class.php';

/**
 * QontoToken::verifyPayload(): checks a "<base64url(json)>.<hmac>" token and gives back its payload and its expiry state.
 *
 * Every token below was computed outside PHP (Python hmac) for entity 1, secret 'secret-123', domain 'trx_v2',
 * scope '5' and id 'abc' (unless said otherwise), with
 *   HMAC-SHA256(key = "qontosync:<domain>:<secret>", message = "<entity>|<scope>|<id>|<first part of the token>").
 * Their expiry is fixed: 4102444800 (year 2100) or 1000000000 (year 2001), so they do not depend on the clock.
 * They also pin the format: a change of it would invalidate every token already sent to a page.
 */
final class verifyPayloadTest extends TestCase
{
    /** {"k":"v","_id":"abc","_exp":4102444800} */
    private const FUTURE = 'eyJrIjoidiIsIl9pZCI6ImFiYyIsIl9leHAiOjQxMDI0NDQ4MDB9.eb1f3d833c6ccc73810a5edef4cf65823136dcab6a47f90e2856ca644506f7b4';
    /** {"k":"v","_id":"abc","_exp":1000000000} */
    private const PAST = 'eyJrIjoidiIsIl9pZCI6ImFiYyIsIl9leHAiOjEwMDAwMDAwMDB9.3b2e52b66a83e849ff129b8eac404bb818538a71088ab6c72201ac6b69d29d5e';
    /** {"k":"v","_id":"abc"} */
    private const NO_EXPIRY = 'eyJrIjoidiIsIl9pZCI6ImFiYyJ9.bae8f20c646d575a584082f95e7da3287f343ad349d4bb243cd541f1190f38e5';
    /** {"k":"v","_id":5,"_exp":4102444800}, signed for the id '5' */
    private const NUMERIC_ID = 'eyJrIjoidiIsIl9pZCI6NSwiX2V4cCI6NDEwMjQ0NDgwMH0.ce0d3a8f60a3a3cb41b096f8128c4f2ed9a0a8a7cb889082940f9275fe68b896';
    /** {"k":"v","_id":"abd","_exp":4102444800}, signed for the id 'abc' */
    private const OTHER_ID_INSIDE = 'eyJrIjoidiIsIl9pZCI6ImFiZCIsIl9leHAiOjQxMDI0NDQ4MDB9.2fb587811316714e883a11c7e03e9a9381b8e5ac0204a412655491750a0e2e73';
    /** {"k":"v","_exp":4102444800} */
    private const NO_ID_INSIDE = 'eyJrIjoidiIsIl9leHAiOjQxMDI0NDQ4MDB9.21f0d67bd5f8ed8408f606750d1a85084988b647d23224745a57cd56ddf5a99f';
    /** {"k":"v","_id":null,"_exp":4102444800} */
    private const NULL_ID_INSIDE = 'eyJrIjoidiIsIl9pZCI6bnVsbCwiX2V4cCI6NDEwMjQ0NDgwMH0.1cd9c9678757036ae29476ed0eb33249496c1718180fad1343ad3ab28023e7eb';
    /** "abc" (a JSON string, not an object) */
    private const NOT_AN_ARRAY = 'ImFiYyI.71b5be9899917bdc3068e93bb9360e021b9465f7aabdfacf9bc35087576e5a5f';
    /** {not json */
    private const NOT_JSON = 'e25vdCBqc29u.356176382cafdd7e82bf184ea28819f9e6267ea6e658cc2f6a3584d315ca95a4';
    /** First part '!!!!' (not base64url), signed as is */
    private const NOT_BASE64 = '!!!!.5da45ed4164da0c7075ac7eee9efe3ad2eb5a697f800eac03db08206134747c5';
    /** {"a":{"b":[1,2]},"label":"Café/été","_id":"abc","_exp":4102444800} */
    private const NESTED = 'eyJhIjp7ImIiOlsxLDJdfSwibGFiZWwiOiJDYWbDqS_DqXTDqSIsIl9pZCI6ImFiYyIsIl9leHAiOjQxMDI0NDQ4MDB9.08aa3d6a3f530d03b379960f3888c77335ffa1f6346d64204e892568bcb19905';
    /** {"_id":"abc","_exp":4102444800} */
    private const ONLY_ID_AND_EXPIRY = 'eyJfaWQiOiJhYmMiLCJfZXhwIjo0MTAyNDQ0ODAwfQ.e9a610d763468c5fb3210e60a343df50a4ae42f09bab383996b7fbece4489fe3';

    /** The class reads the entity and the instance secret from the global $conf of Dolibarr. */
    private function conf(int|string $entity = 1, string $secret = 'secret-123'): void
    {
        $GLOBALS['conf'] = (object) ['entity' => $entity, 'file' => (object) ['instance_unique_id' => $secret]];
    }

    protected function setUp(): void
    {
        $this->conf();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['conf']);
    }

    private function verify(string $token, string $id = 'abc'): ?array
    {
        return QontoToken::verifyPayload('trx_v2', '5', $id, $token);
    }

    public function testAValidTokenGivesItsPayloadWithoutIdAndExpiry(): void
    {
        $this->assertSame(['payload' => ['k' => 'v'], 'expired' => false], $this->verify(self::FUTURE));
    }

    public function testNestedAndUnicodePayloadIsGivenBack(): void
    {
        $this->assertSame(
            ['payload' => ['a' => ['b' => [1, 2]], 'label' => 'Café/été'], 'expired' => false],
            $this->verify(self::NESTED)
        );
    }

    public function testATokenWithOnlyTheIdAndTheExpiryGivesAnEmptyPayload(): void
    {
        $this->assertSame(['payload' => [], 'expired' => false], $this->verify(self::ONLY_ID_AND_EXPIRY));
    }

    public function testAnExpiryInThePastIsAuthenticButExpired(): void
    {
        $this->assertSame(['payload' => ['k' => 'v'], 'expired' => true], $this->verify(self::PAST));
    }

    public function testATokenWithoutExpiryIsExpired(): void
    {
        $this->assertSame(['payload' => ['k' => 'v'], 'expired' => true], $this->verify(self::NO_EXPIRY));
    }

    public function testTokenSignedByTheClassIsExpiredOnlyAfterItsLifetime(): void
    {
        $this->assertFalse($this->verify(QontoToken::signPayload('trx_v2', '5', 'abc', [], 60))['expired']);
        $this->assertTrue($this->verify(QontoToken::signPayload('trx_v2', '5', 'abc', [], -60))['expired']);
    }

    public function testSurroundingSpacesOfDomainScopeAndIdAreIgnored(): void
    {
        $this->assertSame(
            ['payload' => ['k' => 'v'], 'expired' => false],
            QontoToken::verifyPayload(" trx_v2\n", "\t5 ", ' abc ', self::FUTURE)
        );
    }

    public function testTheIdInsideTheTokenIsComparedAsAString(): void
    {
        $this->assertSame(['payload' => ['k' => 'v'], 'expired' => false], $this->verify(self::NUMERIC_ID, '5'));
    }

    /** @return array<string, array{string}> */
    public static function tokensWithAnotherIdInside(): array
    {
        return [
            'other id' => [self::OTHER_ID_INSIDE],
            'no id' => [self::NO_ID_INSIDE],
            'null id' => [self::NULL_ID_INSIDE],
        ];
    }

    #[DataProvider('tokensWithAnotherIdInside')]
    public function testAnAuthenticTokenWhoseInsideIdIsNotTheExpectedOneIsRefused(string $token): void
    {
        $this->assertNull($this->verify($token));
    }

    /** @return array<string, array{string}> */
    public static function authenticTokensWithUnusablePayload(): array
    {
        return ['not an array' => [self::NOT_AN_ARRAY], 'not json' => [self::NOT_JSON], 'not base64url' => [self::NOT_BASE64]];
    }

    #[DataProvider('authenticTokensWithUnusablePayload')]
    public function testAnAuthenticTokenWithAnUnusablePayloadIsRefused(string $token): void
    {
        $this->assertNull($this->verify($token));
    }

    public function testAnotherEntityIsRefused(): void
    {
        $this->conf(2);

        $this->assertNull($this->verify(self::FUTURE));
    }

    public function testAnotherSecretIsRefused(): void
    {
        $this->conf(1, 'other-secret');

        $this->assertNull($this->verify(self::FUTURE));
    }

    /** @return array<string, array{string, string, string}> */
    public static function otherContexts(): array
    {
        return [
            'other domain' => ['trx_v3', '5', 'abc'],
            'other scope' => ['trx_v2', '6', 'abc'],
            'other id' => ['trx_v2', '5', 'abd'],
        ];
    }

    #[DataProvider('otherContexts')]
    public function testAnotherDomainScopeOrIdIsRefused(string $domain, string $scope, string $id): void
    {
        $this->assertNull(QontoToken::verifyPayload($domain, $scope, $id, self::FUTURE));
    }

    public function testATamperedPayloadIsRefused(): void
    {
        // First character of the payload part changed, signature kept
        $this->assertNull($this->verify('f' . substr(self::FUTURE, 1)));
    }

    public function testATamperedSignatureIsRefused(): void
    {
        $this->assertNull($this->verify(substr(self::FUTURE, 0, -1) . '5'));
    }

    /** @return array<string, array{string}> */
    public static function malformedTokens(): array
    {
        $mac = substr(self::FUTURE, strpos(self::FUTURE, '.') + 1);
        $payload = substr(self::FUTURE, 0, strpos(self::FUTURE, '.'));

        return [
            'empty' => [''],
            'no dot' => [$payload . $mac],
            'empty payload part' => ['.' . $mac],
            'empty signature part' => [$payload . '.'],
            'only a dot' => ['.'],
            'extra part' => [self::FUTURE . '.x'],
            'uppercase signature' => [$payload . '.' . strtoupper($mac)],
        ];
    }

    #[DataProvider('malformedTokens')]
    public function testAMalformedTokenIsRefused(string $token): void
    {
        $this->assertNull($this->verify($token));
    }

    /** Authentic tokens signed with an empty part (computed outside PHP like the others): the empty part is refused. */
    private const EMPTY_DOMAIN = 'eyJrIjoidiIsIl9pZCI6ImFiYyIsIl9leHAiOjQxMDI0NDQ4MDB9.1fbf1de0ea4ef885ca2a73b3484c74a9552bbf5b4840e935ca49a0d582ed6ab9';
    private const EMPTY_SCOPE = 'eyJrIjoidiIsIl9pZCI6ImFiYyIsIl9leHAiOjQxMDI0NDQ4MDB9.38b1efa9be223ec7e1d217caac7182cbc0a5791dd21e4e5ea7c22c235cc4d45d';
    /** {"k":"v","_id":"","_exp":4102444800} signed for the empty id */
    private const EMPTY_ID = 'eyJrIjoidiIsIl9pZCI6IiIsIl9leHAiOjQxMDI0NDQ4MDB9.9fb1c63253bbb921d1b71f1a6ae0a387a99335c003b7fd10fbb08962567797be';
    private const EMPTY_SECRET = 'eyJrIjoidiIsIl9pZCI6ImFiYyIsIl9leHAiOjQxMDI0NDQ4MDB9.60869bb6eac754d43db9660cc0fc79c66c8cec3a834d1b531b7bd245c74de5a4';

    /** @return array<string, array{string, string, string, string}> */
    public static function missingParts(): array
    {
        return [
            'empty domain' => ['', '5', 'abc', self::EMPTY_DOMAIN], 'blank domain' => [" \n", '5', 'abc', self::EMPTY_DOMAIN],
            'empty scope' => ['trx_v2', '', 'abc', self::EMPTY_SCOPE], 'blank scope' => ['trx_v2', ' ', 'abc', self::EMPTY_SCOPE],
            'empty id' => ['trx_v2', '5', '', self::EMPTY_ID], 'blank id' => ['trx_v2', '5', "\t", self::EMPTY_ID],
        ];
    }

    #[DataProvider('missingParts')]
    public function testMissingDomainScopeOrIdIsRefusedEvenWithATokenSignedForIt(string $domain, string $scope, string $id, string $token): void
    {
        $this->assertNull(QontoToken::verifyPayload($domain, $scope, $id, $token));
    }

    public function testEmptyTokenIsRefused(): void
    {
        $this->assertNull($this->verify(''));
    }

    public function testNothingIsAcceptedWithoutInstanceSecret(): void
    {
        $this->conf(1, '');
        $this->assertNull($this->verify(self::FUTURE));
        $this->assertNull($this->verify(self::EMPTY_SECRET)); // signed with an empty secret

        $GLOBALS['conf'] = (object) ['entity' => 1, 'file' => (object) []];
        $this->assertNull($this->verify(self::FUTURE));
    }
}
