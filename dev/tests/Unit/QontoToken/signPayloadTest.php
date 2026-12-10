<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// The class under test, from the working tree
require_once __DIR__ . '/../../../../class/reconciliation/qontotoken.class.php';

/**
 * QontoToken::signPayload(): token "<base64url(json)>.<hmac>" carrying a payload, the ID and an expiry.
 *
 * The signature of the token depends on the time (the expiry is in the payload), so it cannot be a fixed value here:
 * its binding to the entity, the domain, the scope, the ID and the secret is checked through verifyPayload(), whose
 * tests pin the signature with values computed outside PHP.
 */
final class signPayloadTest extends TestCase
{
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

    /** Payload of a token, read back from its first part. */
    private function payloadOf(string $token): array
    {
        $b64 = explode('.', $token, 2)[0];
        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        $this->assertIsString($json, 'first part is base64url');
        $data = json_decode($json, true);
        $this->assertIsArray($data);

        return $data;
    }

    public function testTokenIsAPayloadAndAHexSignatureSeparatedByADot(): void
    {
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[0-9a-f]{64}$/', $token);
    }

    public function testPayloadIsInTheTokenWithTheIdAndTheExpiry(): void
    {
        $before = time();
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v', 'n' => 3], 100);
        $after = time();

        $data = $this->payloadOf($token);
        $this->assertSame('v', $data['k']);
        $this->assertSame(3, $data['n']);
        $this->assertSame('abc', $data['_id']);
        $this->assertGreaterThanOrEqual($before + 100, $data['_exp']);
        $this->assertLessThanOrEqual($after + 100, $data['_exp']);
        $this->assertCount(4, $data);
    }

    public function testDefaultLifetimeIsTwoHours(): void
    {
        $before = time();
        $data = $this->payloadOf(QontoToken::signPayload('trx_v2', '5', 'abc', []));
        $after = time();

        $this->assertGreaterThanOrEqual($before + 7200, $data['_exp']);
        $this->assertLessThanOrEqual($after + 7200, $data['_exp']);
    }

    public function testNegativeLifetimeGivesAnExpiryInThePast(): void
    {
        $before = time();
        $data = $this->payloadOf(QontoToken::signPayload('trx_v2', '5', 'abc', [], -60));

        $this->assertLessThanOrEqual($before - 60 + 1, $data['_exp']);
        $this->assertLessThan($before, $data['_exp']);
    }

    public function testEmptyPayloadStillCarriesTheIdAndTheExpiry(): void
    {
        $data = $this->payloadOf(QontoToken::signPayload('trx_v2', '5', 'abc', []));

        $this->assertSame(['_id', '_exp'], array_keys($data));
    }

    public function testIdAndExpiryOfTheCallerPayloadAreReplaced(): void
    {
        $before = time();
        $data = $this->payloadOf(QontoToken::signPayload('trx_v2', '5', 'abc', ['_id' => 'other', '_exp' => 1], 100));

        $this->assertSame('abc', $data['_id']);
        $this->assertGreaterThanOrEqual($before + 100, $data['_exp']);
    }

    public function testSurroundingSpacesAreIgnored(): void
    {
        $token = QontoToken::signPayload(" trx_v2\n", "\t5 ", ' abc ', []);

        $this->assertSame('abc', $this->payloadOf($token)['_id']);
        $this->assertNotNull(QontoToken::verifyPayload('trx_v2', '5', 'abc', $token));
    }

    public function testUnicodeAndSlashesAreKeptAsTheyAre(): void
    {
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['label' => 'Café/été']);
        $json = base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/'), true);

        $this->assertStringContainsString('"label":"Café/été"', $json);
    }

    public function testFirstPartUsesTheUrlSafeAlphabetWithoutPadding(): void
    {
        // Payloads whose base64 contains '+', '/' and '=' with the standard alphabet
        foreach (['>>>>', '????', '>>>', 'a', 'ab'] as $value) {
            $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => $value]);

            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[0-9a-f]{64}$/', $token, $value);
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function missingParts(): array
    {
        return [
            'empty domain' => ['', '5', 'abc'], 'blank domain' => [" \n", '5', 'abc'],
            'empty scope' => ['trx_v2', '', 'abc'], 'blank scope' => ['trx_v2', ' ', 'abc'],
            'empty id' => ['trx_v2', '5', ''], 'blank id' => ['trx_v2', '5', "\t"],
        ];
    }

    #[DataProvider('missingParts')]
    public function testMissingDomainScopeOrIdGivesNoToken(string $domain, string $scope, string $id): void
    {
        $this->assertSame('', QontoToken::signPayload($domain, $scope, $id, ['k' => 'v']));
    }

    public function testNoInstanceSecretGivesNoToken(): void
    {
        $this->conf(1, '');
        $this->assertSame('', QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']));

        $GLOBALS['conf'] = (object) ['entity' => 1, 'file' => (object) []];
        $this->assertSame('', QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']));
    }

    public function testAPayloadThatCannotBeEncodedGivesNoToken(): void
    {
        // Invalid UTF-8: json_encode() fails
        $this->assertSame('', QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => "\xff"]));
    }

    public function testTokenIsAcceptedByVerifyPayload(): void
    {
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']);

        $this->assertSame(['payload' => ['k' => 'v'], 'expired' => false], QontoToken::verifyPayload('trx_v2', '5', 'abc', $token));
    }

    /** @return array<string, array{int|string, string, string, string, string}> */
    public static function otherContexts(): array
    {
        // entity, secret, domain, scope, id used to check the token: each one differs from the signing context
        return [
            'other entity' => [2, 'secret-123', 'trx_v2', '5', 'abc'],
            'other secret' => [1, 'other-secret', 'trx_v2', '5', 'abc'],
            'other domain' => [1, 'secret-123', 'trx_v3', '5', 'abc'],
            'other scope' => [1, 'secret-123', 'trx_v2', '6', 'abc'],
            'other id' => [1, 'secret-123', 'trx_v2', '5', 'abd'],
        ];
    }

    #[DataProvider('otherContexts')]
    public function testTokenIsBoundToEntitySecretDomainScopeAndId(int|string $entity, string $secret, string $domain, string $scope, string $id): void
    {
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']);

        $this->conf($entity, $secret);

        $this->assertNull(QontoToken::verifyPayload($domain, $scope, $id, $token));
    }

    public function testTokenSignedForAnotherEntityIsRefused(): void
    {
        $this->conf(2);
        $token = QontoToken::signPayload('trx_v2', '5', 'abc', ['k' => 'v']);

        $this->conf(1);
        $this->assertNull(QontoToken::verifyPayload('trx_v2', '5', 'abc', $token));

        $this->conf(2);
        $this->assertNotNull(QontoToken::verifyPayload('trx_v2', '5', 'abc', $token));
    }
}
