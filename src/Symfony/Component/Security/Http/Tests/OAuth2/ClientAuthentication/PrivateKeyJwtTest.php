<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\OAuth2\ClientAuthentication;

use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\ES256;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\PrivateKeyJwt;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientAuthenticationInterface;
use Symfony\Component\Security\OAuth\Exception\InvalidArgumentException;

#[Group('legacy')]
#[IgnoreDeprecations]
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

    #[RunInSeparateProcess]
    public function testLoadingItTriggersADeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/security-http 8.3: The "Symfony\Component\Security\Http\OAuth2\ClientAuthentication\PrivateKeyJwt" class is deprecated, use "Symfony\Component\Security\OAuth\ClientAuthentication\PrivateKeyJwt" instead.');

        $this->assertTrue(class_exists(PrivateKeyJwt::class));
    }

    /**
     * The discovery is still accepted, and the issuer it announces is still the audience.
     */
    public function testNamesTheIssuerTheDiscoveryAnnouncesAsAudience()
    {
        $clientAuthentication = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256', 60, null, self::createDiscovery('https://provider.example.com/'));

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        [$header, $payload, $signature] = explode('.', $options['body']['client_assertion']);
        $this->assertSame(PrivateKeyJwt::ASSERTION_TYPE, $options['body']['client_assertion_type']);
        $this->assertSame('https://provider.example.com/', json_decode(self::decodeBase64Url($payload), true)['aud']);
        $this->assertSame(PrivateKeyJwt::EXPLICIT_TYPE, json_decode(self::decodeBase64Url($header), true)['typ']);
        $this->assertTrue((new ES256())->verify(new JWK(self::PRIVATE_JWK), $header.'.'.$payload, self::decodeBase64Url($signature)));
    }

    public function testNamesTheTokenEndpointWithoutADiscovery()
    {
        $clientAuthentication = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256');

        $options = $clientAuthentication->authenticate('test-client-id', 'https://provider.example.com/token', ['body' => []]);

        [$header, $payload] = explode('.', $options['body']['client_assertion']);
        $this->assertSame('https://provider.example.com/token', json_decode(self::decodeBase64Url($payload), true)['aud']);
        $this->assertArrayNotHasKey('typ', json_decode(self::decodeBase64Url($header), true));
    }

    public function testIsAClientAuthenticationReportingItsMethod()
    {
        $clientAuthentication = new PrivateKeyJwt(new JWK(self::PRIVATE_JWK), 'ES256');

        $this->assertInstanceOf(ClientAuthenticationInterface::class, $clientAuthentication);
        $this->assertInstanceOf('Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientAuthenticationInterface', $clientAuthentication);
        $this->assertSame('private_key_jwt', $clientAuthentication->getMethod());
    }

    public function testRejectsAPublicKey()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the given JWK has no "d" parameter: it is the public key');

        new PrivateKeyJwt(new JWK(array_diff_key(self::PRIVATE_JWK, ['d' => true])), 'ES256');
    }

    private static function createDiscovery(string $announcedIssuer): OidcDiscovery
    {
        return new OidcDiscovery(
            new MockHttpClient(new JsonMockResponse(['issuer' => $announcedIssuer])),
            new ArrayAdapter(),
            'https://provider.example.com/.well-known/openid-configuration',
            'https://provider.example.com',
        );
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
