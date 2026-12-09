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

class PreAuthenticatedTest extends AbstractWebTestCase
{
    /**
     * @dataProvider provideFirewalls
     */
    public function testSessionAloneDoesNotAuthenticate(string $firewall, array $credentials)
    {
        $client = $this->createClient(['test_case' => 'PreAuthenticated', 'root_config' => 'config.yml', 'enable_authenticator_manager' => true]);

        $client->request('GET', '/'.$firewall.'/profile', [], [], $credentials);
        $this->assertSame('alice', $client->getResponse()->getContent());

        $client->request('GET', '/'.$firewall.'/profile');
        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    /**
     * @group legacy
     *
     * @dataProvider provideFirewalls
     */
    public function testLegacySessionAloneDoesNotAuthenticate(string $firewall, array $credentials)
    {
        $client = $this->createClient(['test_case' => 'PreAuthenticated', 'root_config' => 'config.yml']);

        $client->request('GET', '/'.$firewall.'/profile', [], [], $credentials);
        $this->assertSame('alice', $client->getResponse()->getContent());

        $client->request('GET', '/'.$firewall.'/profile');
        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public static function provideFirewalls(): iterable
    {
        yield ['x509', ['SSL_CLIENT_S_DN_CN' => 'alice']];
        yield ['x509_lazy', ['SSL_CLIENT_S_DN_CN' => 'alice']];
        yield ['remote_user', ['REMOTE_USER' => 'alice']];
        yield ['remote_user_lazy', ['REMOTE_USER' => 'alice']];
    }
}
