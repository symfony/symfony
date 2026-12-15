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

use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\RememberMeBundle\Security\UserChangingUserProvider;

class RememberMeTest extends AbstractWebTestCase
{
    protected function setUp(): void
    {
        UserChangingUserProvider::$changePassword = false;
    }

    /**
     * @dataProvider provideConfigs
     */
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

    /**
     * @dataProvider provideRememberMeProviderConfigs
     */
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

    public function testLogoutOnAnotherFirewallOfTheContextClearsCookie()
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'shared_context_logout_config.yml', 'enable_authenticator_manager' => true]);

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
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => 'shared_context_clear_on_change_config.yml', 'enable_authenticator_manager' => true]);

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

    /**
     * @dataProvider provideLegacyConfigs
     *
     * @group legacy
     */
    public function testLegacyRememberMe(array $options)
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

    /**
     * @group legacy
     */
    public function testLegacyUserChangeClearsCookie()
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

    /**
     * @dataProvider provideLegacyTwoUserProvidersConfigs
     *
     * @group legacy
     */
    public function testLegacyRememberMeIsRefusedByTheFirewallOfAnotherUserProvider(string $config)
    {
        $client = $this->createClient(['test_case' => 'RememberMe', 'root_config' => $config]);

        $client->request('POST', '/login', ['_username' => 'johannes', '_password' => 'test']);
        $this->assertSame(302, $client->getResponse()->getStatusCode());
        $this->assertNotNull($client->getCookieJar()->get('REMEMBERME'));

        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/profile');
        $this->assertSame('johannes', $client->getResponse()->getContent());

        // the other user provider has a user with the same identifier and password
        $client->getCookieJar()->expire('MOCKSESSID');
        $client->request('GET', '/admin/profile');
        $this->assertRedirect($client->getResponse(), '/admin/login');
    }

    public static function provideLegacyTwoUserProvidersConfigs(): iterable
    {
        yield 'persistent tokens' => ['legacy_two_user_providers_persistent_config.yml'];
        yield 'signature tokens' => ['legacy_two_user_providers_signature_config.yml'];
    }

    /**
     * @group legacy
     */
    public function testLegacySessionLessRememberMeLogout()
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

    /**
     * @group legacy
     */
    public function testLegacyLogoutOnAnotherFirewallOfTheContextClearsCookie()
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

    public static function provideConfigs(): iterable
    {
        yield [['root_config' => 'config_session.yml']];
        yield [['root_config' => 'config_persistent.yml']];
    }

    public static function provideLegacyConfigs()
    {
        yield [['root_config' => 'legacy_config_session.yml']];
        yield [['root_config' => 'legacy_config_persistent.yml']];
    }
}
