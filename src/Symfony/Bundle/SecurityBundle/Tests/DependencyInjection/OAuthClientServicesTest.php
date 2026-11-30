<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

#[RequiresPhpExtension('openssl')]
class OAuthClientServicesTest extends TestCase
{
    private const SIGNING_KEY = '{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}';

    /**
     * Code written for 8.2 types these services with the names security-http deprecates, and still gets them from a dumped container.
     */
    #[DataProvider('provideServices')]
    public function testTheBuiltServicesSatisfyTheDeprecatedTypes(string $parent, array $arguments, string $legacyClass)
    {
        $services = new ContainerBuilder();
        (new PhpFileLoader($services, new FileLocator(\dirname(__DIR__, 2).'/Resources/config')))->load('security_authenticator_oidc_login.php');

        $container = new ContainerBuilder();
        $container->register('clock', Clock::class);
        foreach ([$parent, 'security.oauth2.dpop.signing_key', 'security.oauth2.client_authentication.private_key_jwt.signing_key'] as $id) {
            $container->setDefinition($id, clone $services->getDefinition($id));
        }
        $definition = $container->setDefinition('oauth_client_service', new ChildDefinition($parent))->setPublic(true);
        foreach ($arguments as $index => $argument) {
            $definition->replaceArgument($index, $argument);
        }
        $container->compile();

        $class = 'OAuthClientServicesContainer'.md5($parent);
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));

        $this->assertInstanceOf($legacyClass, (new $class())->get('oauth_client_service'));
    }

    public static function provideServices(): iterable
    {
        $legacyNamespace = 'Symfony\Component\Security\Http\OAuth2\\';

        yield ['security.oauth2.client_authentication.none', [], $legacyNamespace.'ClientAuthentication\NoClientAuthentication'];
        yield ['security.oauth2.client_authentication.client_secret_basic', ['client-secret'], $legacyNamespace.'ClientAuthentication\ClientSecretBasic'];
        yield ['security.oauth2.client_authentication.client_secret_post', ['client-secret'], $legacyNamespace.'ClientAuthentication\ClientSecretPost'];
        yield ['security.oauth2.client_authentication.client_secret_jwt', ['a-client-secret-of-thirty-two-by', 'HS256', 60, 4 => null], $legacyNamespace.'ClientAuthentication\ClientSecretJwt'];
        yield ['security.oauth2.client_authentication.private_key_jwt', [(new ChildDefinition('security.oauth2.client_authentication.private_key_jwt.signing_key'))->replaceArgument(0, self::SIGNING_KEY), 'ES256', 60, 4 => null], $legacyNamespace.'ClientAuthentication\PrivateKeyJwt'];
        yield ['security.oauth2.client_authentication.tls_client_auth', [], $legacyNamespace.'ClientAuthentication\TlsClientAuth'];
        yield ['security.oauth2.client_authentication.self_signed_tls_client_auth', [], $legacyNamespace.'ClientAuthentication\SelfSignedTlsClientAuth'];
        yield ['security.oauth2.dpop.proof_factory', [(new ChildDefinition('security.oauth2.dpop.signing_key'))->replaceArgument(0, self::SIGNING_KEY), 'ES256'], $legacyNamespace.'Dpop\DpopProofFactory'];
    }
}
