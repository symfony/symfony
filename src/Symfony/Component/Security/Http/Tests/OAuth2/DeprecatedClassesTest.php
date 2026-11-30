<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\OAuth2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\OAuth\AccessTokenType\AccessTokenTypeInterface;
use Symfony\Component\Security\OAuth\AccessTokenType\BearerTokenType;
use Symfony\Component\Security\OAuth\AccessTokenType\DpopTokenType;
use Symfony\Component\Security\OAuth\ClientAuthentication\AbstractClientAssertion;
use Symfony\Component\Security\OAuth\ClientAuthentication\AbstractTlsClientAuth;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientAuthenticationInterface;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientSecretBasic;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientSecretJwt;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientSecretPost;
use Symfony\Component\Security\OAuth\ClientAuthentication\NoClientAuthentication;
use Symfony\Component\Security\OAuth\ClientAuthentication\PrivateKeyJwt;
use Symfony\Component\Security\OAuth\ClientAuthentication\SelfSignedTlsClientAuth;
use Symfony\Component\Security\OAuth\ClientAuthentication\TlsClientAuth;
use Symfony\Component\Security\OAuth\Dpop\DpopProofFactory;
use Symfony\Component\Security\OAuth\JwsAlgorithms;

class DeprecatedClassesTest extends TestCase
{
    #[DataProvider('provideDeprecatedClasses')]
    #[RunInSeparateProcess]
    public function testNewClassesSatisfyLegacyTypes(string $legacyName, string $name)
    {
        $this->assertFalse(class_exists($legacyName, false) || interface_exists($legacyName, false));
        $this->assertTrue(is_a($name, $legacyName, true));
    }

    #[DataProvider('provideDeprecatedClasses')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[RunInSeparateProcess]
    public function testLoadingTheLegacyNameFirstTriggersADeprecation(string $legacyName, string $name)
    {
        $this->assertFalse(class_exists($name, false) || interface_exists($name, false));
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/security-http 8.3: The "%s" %s is deprecated, use "%s" instead.', $legacyName, str_ends_with($name, 'Interface') ? 'interface' : 'class', $name));

        $this->assertSame($name, (new \ReflectionClass($legacyName))->getName());
    }

    public static function provideDeprecatedClasses(): iterable
    {
        yield ['Symfony\Component\Security\Http\OAuth2\AccessTokenType\AccessTokenTypeInterface', AccessTokenTypeInterface::class];
        yield ['Symfony\Component\Security\Http\OAuth2\AccessTokenType\BearerTokenType', BearerTokenType::class];
        yield ['Symfony\Component\Security\Http\OAuth2\AccessTokenType\DpopTokenType', DpopTokenType::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\AbstractClientAssertion', AbstractClientAssertion::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\AbstractTlsClientAuth', AbstractTlsClientAuth::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientAuthenticationInterface', ClientAuthenticationInterface::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretBasic', ClientSecretBasic::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretJwt', ClientSecretJwt::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretPost', ClientSecretPost::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\PrivateKeyJwt', PrivateKeyJwt::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\NoClientAuthentication', NoClientAuthentication::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\SelfSignedTlsClientAuth', SelfSignedTlsClientAuth::class];
        yield ['Symfony\Component\Security\Http\OAuth2\ClientAuthentication\TlsClientAuth', TlsClientAuth::class];
        yield ['Symfony\Component\Security\Http\OAuth2\Dpop\DpopProofFactory', DpopProofFactory::class];
        yield ['Symfony\Component\Security\Http\OAuth2\JwsAlgorithms', JwsAlgorithms::class];
    }
}
