<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authenticator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\PreAuthenticatedToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\Authenticator\Debug\UnsupportedReasons;
use Symfony\Component\Security\Http\Authenticator\RemoteUserAuthenticator;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class RemoteUserAuthenticatorTest extends TestCase
{
    #[DataProvider('provideAuthenticators')]
    public function testSupport(InMemoryUserProvider $userProvider, RemoteUserAuthenticator $authenticator, $parameterName)
    {
        $request = $this->createRequest([$parameterName => 'TheUsername']);

        $this->assertTrue($authenticator->supports($request));
    }

    public function testSupportNoUser()
    {
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), new TokenStorage(), 'main');

        $this->assertFalse($authenticator->supports($this->createRequest([])));
        $this->assertFalse($authenticator->supports($this->createRequest(['REMOTE_USER' => ''])));
    }

    public function testSupportNoUserClearsToken()
    {
        $tokenStorage = new TokenStorage();
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), $tokenStorage, 'main');

        $tokenStorage->setToken(new PreAuthenticatedToken(new InMemoryUser('username', null), 'main'));
        $this->assertFalse($authenticator->supports($this->createRequest([])));
        $this->assertNull($tokenStorage->getToken());

        $tokenStorage->setToken(new PreAuthenticatedToken(new InMemoryUser('username', null), 'main'));
        $this->assertFalse($authenticator->supports($this->createRequest(['REMOTE_USER' => ''])));
        $this->assertNull($tokenStorage->getToken());
    }

    public function testSupportUserNamedZero()
    {
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), new TokenStorage(), 'main');

        $this->assertTrue($authenticator->supports($this->createRequest(['REMOTE_USER' => '0'])));
    }

    public function testSupportNoUserClearsTokenLoadedLaterFromSession()
    {
        $tokenStorage = new TokenStorage();
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), $tokenStorage, 'main');

        $request = $this->createRequest([]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->cookies->set($request->getSession()->getName(), 'session-id');

        $this->assertNull($authenticator->supports($request));

        $tokenStorage->setToken(new PreAuthenticatedToken(new InMemoryUser('username', null), 'main'));
        $this->assertFalse($authenticator->supports($request));
        $this->assertNull($tokenStorage->getToken());
    }

    public function testSupportNoUserWhenAnotherPreAuthenticatedUserIsFound()
    {
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), new TokenStorage(), 'main');

        $request = $this->createRequest([]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->cookies->set($request->getSession()->getName(), 'session-id');
        $request->attributes->set('_pre_authenticated_username', 'username');

        $this->assertFalse($authenticator->supports($request));
    }

    public function testSupportTokenStorageWithToken()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new PreAuthenticatedToken(new InMemoryUser('username', null), 'main'));

        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), $tokenStorage, 'main');

        $this->assertFalse($authenticator->supports($this->createRequest(['REMOTE_USER' => 'username'])));
        $this->assertTrue($authenticator->supports($this->createRequest(['REMOTE_USER' => 'another_username'])));
    }

    #[DataProvider('provideAuthenticators')]
    public function testAuthenticate(InMemoryUserProvider $userProvider, RemoteUserAuthenticator $authenticator, $parameterName)
    {
        $request = $this->createRequest([$parameterName => 'TheUsername']);

        $authenticator->supports($request);

        $userProvider->createUser($user = new InMemoryUser('TheUsername', null));

        $passport = $authenticator->authenticate($request);
        $this->assertTrue($user->isEqualTo($passport->getUser()));
    }

    public static function provideAuthenticators()
    {
        $userProvider = new InMemoryUserProvider();
        yield [$userProvider, new RemoteUserAuthenticator($userProvider, new TokenStorage(), 'main'), 'REMOTE_USER'];

        $userProvider = new InMemoryUserProvider();
        yield [$userProvider, new RemoteUserAuthenticator($userProvider, new TokenStorage(), 'main', 'CUSTOM_USER_PARAMETER'), 'CUSTOM_USER_PARAMETER'];
    }

    public function testUnsupportedReasons()
    {
        $tokenStorage = new TokenStorage();
        $authenticator = new RemoteUserAuthenticator(new InMemoryUserProvider(), $tokenStorage, 'main');

        $request = $this->createRequest([]);
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertFalse($authenticator->supports($request));
        $this->assertSame(['User key was not found: "REMOTE_USER".'], $reasons->all());

        $request = $this->createRequest(['REMOTE_USER' => '']);
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertFalse($authenticator->supports($request));
        $this->assertSame(['User key is empty: "REMOTE_USER".'], $reasons->all());

        $tokenStorage->setToken(new PreAuthenticatedToken(new InMemoryUser('username', null), 'main'));
        $request = $this->createRequest(['REMOTE_USER' => 'username']);
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertFalse($authenticator->supports($request));
        $this->assertSame(['the user "username" already has a pre-authenticated token for this firewall'], $reasons->all());

        $request = $this->createRequest(['REMOTE_USER' => 'another_username']);
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());

        $this->assertTrue($authenticator->supports($request));
        $this->assertSame([], $reasons->all());
    }

    private function createRequest(array $server)
    {
        return new Request([], [], [], [], [], $server);
    }
}
