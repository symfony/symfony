<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\OAuth\Tests\ClientAuthentication;

use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\ES256;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\OAuth\ClientAuthentication\AbstractClientAssertion;
use Symfony\Component\Security\OAuth\ClientAuthentication\PrivateKeyJwt;
use Symfony\Component\Security\OAuth\Exception\InvalidArgumentException;
use Symfony\Component\Security\OAuth\IssuerProviderInterface;

#[RequiresPhpExtension('openssl')]
class PrivateKeyJwtTest extends TestCase
{
    private const PRIVATE_JWK = [
        'kty' => 'EC',
        'crv' => 'P-256',
        'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
        'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
        'd' => 'iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220',
    ];

    /**
     * Another key pair entirely: an assertion signed with the key above does not verify against it.
     */
    private const FOREIGN_PUBLIC_JWK = [
        'kty' => 'EC',
        'crv' => 'P-256',
        'x' => 'N1aUu8Pd2WdClkpCQ4QCPnGjYe_bTmDgEaSoxy5LhTw',
        'y' => 'Yr1v-tCNxE8QgAGlartrJAi343bI8VlAaNvgCOp8Azs',
    ];

    public function testSendsTheAssertionInTheBodyAndLeavesTheRestOfItAlone()
    {
        $options = $this->createClientAuthentication()->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => [
            'grant_type' => 'authorization_code',
            'client_id' => 'test-client-id',
        ]]);

        $this->assertSame('urn:ietf:params:oauth:client-assertion-type:jwt-bearer', $options['body']['client_assertion_type']);
        $this->assertSame(AbstractClientAssertion::ASSERTION_TYPE, $options['body']['client_assertion_type']);
        $this->assertSame('authorization_code', $options['body']['grant_type']);
        $this->assertSame('test-client-id', $options['body']['client_id']);
        $this->assertArrayNotHasKey('auth_basic', $options);
    }

    /**
     * The client is both the issuer and the subject of the assertion.
     *
     * RFC 7523, Section 3 also makes the token endpoint the request goes to the audience, so
     * that the provider it is sent to is the only one that can use it.
     */
    public function testNamesTheClientAsIssuerAndSubjectAndTheTokenEndpointAsAudience()
    {
        $options = $this->createClientAuthentication()->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $claims = self::decodePayload($options['body']['client_assertion']);

        $this->assertSame('test-client-id', $claims['iss']);
        $this->assertSame('test-client-id', $claims['sub']);
        $this->assertSame('https://provider.example.com/token', $claims['aud']);
    }

    public function testSignsTheAssertionWithThePrivateKeyOfTheClient()
    {
        $options = $this->createClientAuthentication()->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        [$header, $payload, $signature] = explode('.', $options['body']['client_assertion']);

        $this->assertTrue((new ES256())->verify(new JWK(self::PRIVATE_JWK), $header.'.'.$payload, self::decodeBase64Url($signature)));
        $this->assertFalse((new ES256())->verify(new JWK(self::FOREIGN_PUBLIC_JWK), $header.'.'.$payload, self::decodeBase64Url($signature)));
        $this->assertSame(['alg' => 'ES256'], self::decodeHeader($options['body']['client_assertion']));
    }

    /**
     * A client that publishes several keys makes the provider pick the right one by naming it.
     *
     * OIDC Core 1.0, Section 10.1 covers this; a client that publishes a single unnamed key
     * sends no "kid" at all rather than an empty one.
     */
    public function testSetsTheKeyIdentifierHeaderOnlyWhenTheKeyCarriesOne()
    {
        $named = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK + ['kid' => 'client-signing-key']), 'ES256');
        $options = $named->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertSame('client-signing-key', self::decodeHeader($options['body']['client_assertion'])['kid']);

        $options = $this->createClientAuthentication()->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertArrayNotHasKey('kid', self::decodeHeader($options['body']['client_assertion']));
    }

    public function testDatesTheAssertionWithTheClockAndExpiresItAfterTheGivenLifetime()
    {
        $clientAuthentication = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 30, new MockClock('2026-09-08 10:00:00'));

        $claims = self::decodePayload($clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []])['body']['client_assertion']);

        $this->assertSame(strtotime('2026-09-08 10:00:00 UTC'), $claims['iat']);
        $this->assertSame(strtotime('2026-09-08 10:00:30 UTC'), $claims['exp']);
    }

    #[Group('time-sensitive')]
    public function testDatesTheAssertionWithTheCurrentTimeWithoutAClock()
    {
        ClockMock::withClockMock(strtotime('2026-09-08 10:00:00 UTC'));

        $claims = self::decodePayload((new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 30))->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []])['body']['client_assertion']);

        $this->assertSame(strtotime('2026-09-08 10:00:00 UTC'), $claims['iat']);
        $this->assertSame(strtotime('2026-09-08 10:00:30 UTC'), $claims['exp']);
    }

    /**
     * The "jti" is what a provider rejects a replayed assertion on.
     *
     * RFC 7523, Section 3, item 7 defines it, so two assertions must never share one, not even
     * when they are built in the same second for the same request.
     */
    public function testGivesEveryAssertionAnIdentifierOfItsOwn()
    {
        $clientAuthentication = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 60, new MockClock('2026-09-08 10:00:00'));

        $first = self::decodePayload($clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []])['body']['client_assertion']);
        $second = self::decodePayload($clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []])['body']['client_assertion']);

        $this->assertNotEmpty($first['jti']);
        $this->assertNotSame($first['jti'], $second['jti']);
    }

    /**
     * A MAC algorithm would sign with the secret the provider also holds.
     *
     * Only the client is supposed to be able to make this signature, which is the whole point
     * of the method.
     */
    public function testRejectsAMacAlgorithm()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "HS256" algorithm cannot sign a "private_key_jwt" client assertion. Use one of "RS256", "RS384", "RS512", "ES256", "ES384", "ES512", "PS256", "PS384", "PS512".');

        new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'HS256');
    }

    public function testRejectsAnUnknownAlgorithm()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "none" algorithm cannot sign a "private_key_jwt" client assertion.');

        new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'none');
    }

    public function testRejectsAPublicKey()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the given JWK has no "d" parameter: it is the public key');

        new PrivateKeyJwt(new JWK(self::FOREIGN_PUBLIC_JWK), 'ES256');
    }

    public function testRejectsAKeyOfTheWrongType()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "ES256" algorithm signs with a key of the "EC" type, and the given JWK is of the "RSA" type.');

        new PrivateKeyJwt(new JWK(['kty' => 'RSA', 'n' => 'xGkQ', 'e' => 'AQAB', 'd' => 'Vh6-Q']), 'ES256');
    }

    public function testRejectsAKeyOnTheWrongCurve()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "ES256" algorithm signs with a key on the "P-256" curve (RFC 7518, Section 3.4), and the given JWK is on the "P-384" curve.');

        new PrivateKeyJwt(new JWK(['crv' => 'P-384'] + self::PRIVATE_JWK), 'ES256');
    }

    public function testRejectsASymmetricKeyForWhatItIs()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "RS256" algorithm signs with a key of the "RSA" type, and the given JWK is of the "oct" type.');

        new PrivateKeyJwt(new JWK(['kty' => 'oct', 'k' => 'c2VjcmV0']), 'RS256');
    }

    public function testRejectsALifetimeThatIsNotPositive()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The lifetime of an OAuth2 client assertion must be a positive number of seconds, got 0.');

        new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 0);
    }

    public function testReportsItsMethod()
    {
        $this->assertSame('private_key_jwt', $this->createClientAuthentication()->getMethod());
    }

    /**
     * FAPI 2.0 Security Profile, Section 5.3.2.1 takes the issuer and nothing else: an assertion
     * made for one endpoint of a provider authenticates the client at every other endpoint of
     * that same provider.
     */
    public function testNamesTheIssuerAsAudienceWhenOneIsGiven()
    {
        $clientAuthentication = $this->createClientAuthentication($this->createIssuerProvider('https://provider.example.com'));

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertSame('https://provider.example.com', self::decodePayload($options['body']['client_assertion'])['aud']);
    }

    /**
     * The issuer is named as it is spelled, trailing slash included: the audience a provider verifies against is the one it writes itself.
     */
    public function testNamesTheIssuerEvenWhenItEndsWithASlash()
    {
        $clientAuthentication = $this->createClientAuthentication($this->createIssuerProvider('https://provider.example.com/'));

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertSame('https://provider.example.com/', self::decodePayload($options['body']['client_assertion'])['aud']);
    }

    /**
     * The issuer is read when an assertion is signed, never when the client is built, since reading it may fetch the discovery document.
     */
    public function testReadsTheIssuerForEachAssertionAndNotBefore()
    {
        $issuerProvider = $this->createMock(IssuerProviderInterface::class);
        $issuerProvider->expects($this->exactly(2))->method('getIssuer')->willReturn('https://provider.example.com');

        $clientAuthentication = $this->createClientAuthentication($issuerProvider);
        $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);
        $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);
    }

    /**
     * draft-ietf-oauth-rfc7523bis: "Client authentication JWTs SHOULD be explicitly typed".
     */
    public function testTypesTheAssertionExplicitlyWhenItNamesTheIssuer()
    {
        $clientAuthentication = $this->createClientAuthentication($this->createIssuerProvider('https://provider.example.com'));

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertSame('client-authentication+jwt', self::decodeHeader($options['body']['client_assertion'])['typ']);
    }

    /**
     * The type signals compliance with draft-ietf-oauth-rfc7523bis, which forbids the token endpoint as the audience.
     */
    public function testTypesNothingWhenTheAssertionNamesTheEndpoint()
    {
        $clientAuthentication = $this->createClientAuthentication();

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        $this->assertArrayNotHasKey('typ', self::decodeHeader($options['body']['client_assertion']));
    }

    private function createIssuerProvider(string $issuer): IssuerProviderInterface
    {
        $issuerProvider = $this->createStub(IssuerProviderInterface::class);
        $issuerProvider->method('getIssuer')->willReturn($issuer);

        return $issuerProvider;
    }

    private function createClientAuthentication(?IssuerProviderInterface $issuer = null): PrivateKeyJwt
    {
        return new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 60, null, $issuer);
    }

    private static function decodeHeader(string $assertion): array
    {
        return json_decode(self::decodeBase64Url(explode('.', $assertion)[0]), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function decodePayload(string $assertion): array
    {
        return json_decode(self::decodeBase64Url(explode('.', $assertion)[1]), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function decodeBase64Url(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'));
    }

    public function testTheOptionsAreASensitiveParameter()
    {
        $method = new \ReflectionMethod(PrivateKeyJwt::class, 'authenticate');

        $this->assertNotEmpty($method->getParameters()[2]->getAttributes(\SensitiveParameter::class));
        $this->assertNotEmpty($method->getPrototype()->getParameters()[2]->getAttributes(\SensitiveParameter::class));
    }
}
