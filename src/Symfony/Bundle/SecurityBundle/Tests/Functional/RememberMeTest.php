<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\RememberMeBundle\Security\UserChangingUserProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Http\RememberMe\PersistentRememberMeHandler;

class RememberMeTest extends AbstractWebTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        UserChangingUserProvider::$changePassword = false;
    }

    #[DataProvider('provideConfigs')]
    public function testRememberMe(array $options)
    {
        $client = $this->createClient(array_merge_recursive(['root_config' => 'config.yml', 'test_case' => 'RememberMe'], $options));
        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $client->request('GET', '/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent());

        // clear session, this should trigger remember me on the next request
        $client->getCookieJar()->expire('MOCKSESSID');

        $client->request('GET', '/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent(), 'Not logged in after resetting session.');

        // logout, this should clear the remember-me cookie
        $client->request('GET', '/logout');
        $this->assertSame(302, $client->getResponse()->getStatusCode(), 'Logout unsuccessful.');
        $this->assertNull($client->getCookieJar()->get('REMEMBERME'));
    }

    #[TestWith(['http://localhost', 'REMEMBERME'])]
    #[TestWith(['https://localhost', '__Host-REMEMBERME'])]
    public function testPrefixOfTheCookieNameFollowsTheRequest(string $host, string $cookieName)
    {
        $client = $this->createClient(['root_config' => ['config.yml', 'config_prefixed_name.yml'], 'test_case' => 'RememberMe']);
        $client->request('POST', $host.'/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertArrayHasKey($cookieName, $client->getCookieJar()->allValues($host.'/'));

        $client->getCookieJar()->expire('MOCKSESSID');

        $client->request('GET', $host.'/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent());

        $client->request('GET', $host.'/logout');
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertNull($client->getCookieJar()->get($cookieName));
    }

    #[DataProvider('provideConfigs')]
    public function testAnonymousRequestLeavesTheDependenciesOfAuthenticatorsAndVotersUninitialized(array $options)
    {
        $client = $this->createClient(array_merge_recursive(['root_config' => 'config.yml', 'test_case' => 'RememberMe'], $options));
        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');

        $container = self::getContainer();
        $this->assertUninitializedLazyObject($container->get('security.authenticator.remember_me.default'), 'rememberMeHandler');
        $this->assertUninitializedLazyObject($container->get('security.access.expression_voter'), 'expressionLanguage');
    }

    public function testUserChangeClearsCookie()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'clear_on_change_config.yml']);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($cookie = $cookieJar->get('REMEMBERME'));

        UserChangingUserProvider::$changePassword = true;

        // change password (through user provider), this deauthenticates the session
        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');
        $this->assertNull($cookieJar->get('REMEMBERME'));

        // restore the old remember me cookie, it should no longer be valid
        $cookieJar->set($cookie);
        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');
    }

    #[DataProvider('provideClearOnChangeConfigs')]
    public function testUserChangeInvalidatesRememberMeCookie(string $rootConfig, bool $usesTokenProvider)
    {
        if ($usesTokenProvider && !self::persistentHandlerBindsSignatureProperties()) {
            $this->markTestSkipped('Requires symfony/security-http 6.4 or higher.');
        }

        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => $rootConfig]);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($cookieJar->get('REMEMBERME'));

        // clear the session, only the remember-me cookie is left to authenticate
        $cookieJar->expire('MOCKSESSID');

        UserChangingUserProvider::$changePassword = true;

        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');

        // the failed login clears the cookie, which is what deletes the token
        $this->assertNull($cookieJar->get('REMEMBERME'));
    }

    public function testRememberMeTokenIsRefusedByTheFirewallOfAnotherUserProvider()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'two_user_providers_persistent_config.yml']);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($cookieJar->get('REMEMBERME'));

        $cookieJar->expire('MOCKSESSID');

        // the firewalls share the token provider, and the other user provider has a user with the same identifier and password
        $client->request('GET', '/admin/profile');
        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    #[DataProvider('provideRememberMeProviderConfigs')]
    public function testRememberMeUsesTheProviderThatAuthenticatedTheUser(string $config)
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => $config]);

        $client->request('POST', '/login', ['_username' => 'johannes', '_password' => 'test']);
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertNotNull($client->getCookieJar()->get('REMEMBERME'));

        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/profile');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/admin/profile');
        $this->assertNotSame(200, $client->getResponse()->getStatusCode());
    }

    public static function provideRememberMeProviderConfigs(): iterable
    {
        yield 'two firewalls, persistent tokens' => ['two_user_providers_firewalls_persistent_config.yml'];
        yield 'two firewalls, signature tokens' => ['two_user_providers_firewalls_signature_config.yml'];
        yield 'one firewall, persistent tokens' => ['two_user_providers_single_persistent_config.yml'];
        yield 'one firewall, signature tokens' => ['two_user_providers_single_signature_config.yml'];
        yield 'one firewall, another provider for http_basic' => ['two_user_providers_http_basic_config.yml'];
    }

    public function testSessionLessRememberMeLogout()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'stateless_config.yml']);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $cookieJar = $client->getCookieJar();
        $cookieJar->expire(session_name());

        $this->assertNotNull($cookieJar->get('REMEMBERME'));
        $this->assertSame('lax', $cookieJar->get('REMEMBERME')->getSameSite());

        $client->request('GET', '/logout');
        $this->assertSame(302, $client->getResponse()->getStatusCode(), 'Logout unsuccessful.');
        $this->assertNull($cookieJar->get('REMEMBERME'));
    }

    public function testRememberMeCookieExpiresWithTheClock()
    {
        self::mockTime('2037-01-01 00:00:00 UTC');
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => ['config.yml', 'config_session.yml']]);
        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent());

        self::mockTime('+1 year +1 day');

        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');
    }

    public function testLogoutOnAnotherFirewallOfTheContextClearsCookie()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'shared_context_logout_config.yml']);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($cookieJar->get('REMEMBERME'));

        $client->request('GET', '/admin/logout');
        $this->assertSame(302, $client->getResponse()->getStatusCode(), 'Logout unsuccessful.');
        $this->assertNull($cookieJar->get('REMEMBERME'));

        $client->request('GET', '/profile');
        $this->assertRedirect($client->getResponse(), '/login');
    }

    public function testUserChangeOnAnotherFirewallOfTheContextClearsCookie()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'shared_context_clear_on_change_config.yml']);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);

        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($cookieJar->get('REMEMBERME'));

        UserChangingUserProvider::$changePassword = true;

        $client->request('GET', '/profile');
        $this->assertSame(401, $client->getResponse()->getStatusCode());
        $this->assertNull($cookieJar->get('REMEMBERME'));
    }

    public function testStatelessRouteDoesNotUseSession()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => ['config.yml', 'config_session.yml'], 'debug' => true]);
        $client->catchExceptions(false);

        $client->request('GET', '/stateless');
        $this->assertSame('stateless', $client->getResponse()->getContent());

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $client->request('GET', '/stateless');
        $this->assertSame('stateless', $client->getResponse()->getContent());
    }

    public function testProfilerDoesNotTriggerLazyFirewallOnStatelessRoute()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'lazy_config.yml', 'debug' => true]);
        $client->catchExceptions(false);

        $client->request('POST', '/login', [
            '_username' => 'johannes',
            '_password' => 'test',
        ]);
        $this->assertSame(302, $client->getResponse()->getStatusCode());

        $cookieJar = $client->getCookieJar();
        $this->assertNotNull($authProfileToken = $cookieJar->get('default_auth_profile_token')?->getValue());

        $client->request('GET', '/stateless');
        $this->assertSame('stateless', $client->getResponse()->getContent());
        $this->assertSame($authProfileToken, $cookieJar->get('default_auth_profile_token')?->getValue());

        $cookieJar->expire('MOCKSESSID');

        $client->request('GET', '/stateless');
        $this->assertSame('stateless', $client->getResponse()->getContent());
        $this->assertFalse($client->getProfile()->getCollector('security')->isAuthenticated());
        $this->assertSame($authProfileToken, $cookieJar->get('default_auth_profile_token')?->getValue());

        $client->request('GET', '/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent());
    }

    public static function provideConfigs(): iterable
    {
        yield [['root_config' => 'config_session.yml']];
        yield [['root_config' => 'config_persistent.yml']];
    }

    public static function provideClearOnChangeConfigs(): iterable
    {
        yield ['clear_on_change_config.yml', false];
        yield ['clear_on_change_persistent_config.yml', true];
        yield ['clear_on_change_explicit_persistent_config.yml', true];
    }

    private static function persistentHandlerBindsSignatureProperties(): bool
    {
        foreach ((new \ReflectionMethod(PersistentRememberMeHandler::class, '__construct'))->getParameters() as $parameter) {
            if ('signatureProperties' === $parameter->getName()) {
                return true;
            }
        }

        return false;
    }

    private function assertUninitializedLazyObject(object $service, string $property): void
    {
        $dependency = (new \ReflectionProperty($service, $property))->getValue($service);

        $this->assertTrue((new \ReflectionClass($dependency))->isUninitializedLazyObject($dependency), \sprintf('The "%s" property of "%s" is not an uninitialized lazy object.', $property, get_debug_type($service)));
    }
}
