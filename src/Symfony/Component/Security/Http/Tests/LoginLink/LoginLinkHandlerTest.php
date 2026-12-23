<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\LoginLink;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\Signature\ExpiredSignatureStorage;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\LoginLink\Exception\ExpiredLoginLinkException;
use Symfony\Component\Security\Http\LoginLink\Exception\InvalidLoginLinkException;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandler;

class LoginLinkHandlerTest extends TestCase
{
    private UrlGeneratorInterface $router;
    private TestLoginLinkHandlerUserProvider $userProvider;
    private PropertyAccessorInterface $propertyAccessor;
    private ExpiredSignatureStorage $expiredLinkStorage;
    private CacheItemPoolInterface $expiredLinkCache;

    protected function setUp(): void
    {
        $this->userProvider = new TestLoginLinkHandlerUserProvider();
        $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
        $this->expiredLinkCache = new ArrayAdapter();
        $this->expiredLinkStorage = new ExpiredSignatureStorage($this->expiredLinkCache, 360);
    }

    #[DataProvider('provideCreateLoginLinkData')]
    #[Group('time-sensitive')]
    public function testCreateLoginLink($user, array $extraProperties, ?Request $request = null)
    {
        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->router->expects($this->once())
            ->method('generate')
            ->with(
                'app_check_login_link_route',
                $this->callback(fn ($parameters) => 'weaverryan' === $parameters['user']
                    && isset($parameters['expires'])
                    && isset($parameters['hash'])
                     // allow a small expiration offset to avoid time-sensitivity
                    && abs(time() + 600 - $parameters['expires']) <= 1
                    // make sure hash is what we expect
                    && $parameters['hash'] === $this->createSignatureHash('weaverryan', $parameters['expires'], $extraProperties)
                ),
                UrlGeneratorInterface::ABSOLUTE_URL
            )
            ->willReturn('https://example.com/login/verify?user=weaverryan&hash=abchash&expires=1601235000');

        if ($request) {
            $this->router->expects($this->once())
                ->method('getContext')
                ->willReturn($currentRequestContext = new RequestContext());

            $series = [
                $this->equalTo((new RequestContext())->fromRequest($request)->setParameter('_locale', $request->getLocale())),
                $currentRequestContext,
            ];

            $this->router->expects($this->exactly(2))
                ->method('setContext')
                ->willReturnCallback(function (RequestContext $context) use (&$series) {
                    $expectedContext = array_shift($series);

                    if ($expectedContext instanceof Constraint) {
                        $expectedContext->evaluate($context);
                    } else {
                        $this->assertSame($expectedContext, $context);
                    }
                });
        }

        $loginLink = $this->createLinker([], array_keys($extraProperties))->createLoginLink($user, $request);
        $this->assertSame('https://example.com/login/verify?user=weaverryan&hash=abchash&expires=1601235000', $loginLink->getUrl());
    }

    public static function provideCreateLoginLinkData()
    {
        yield [
            new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'),
            ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'],
            Request::create('https://example.com'),
        ];

        yield [
            new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'),
            ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'],
        ];

        yield [
            new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'),
            ['lastAuthenticatedAt' => ''],
        ];

        yield [
            new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash', new \DateTimeImmutable('2020-06-01 00:00:00', new \DateTimeZone('+0000'))),
            ['lastAuthenticatedAt' => '2020-06-01T00:00:00+00:00'],
        ];
    }

    public function testCreateLoginLinkWithLifetime()
    {
        $extraProperties = ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'];

        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->router->expects($this->once())
            ->method('generate')
            ->with(
                'app_check_login_link_route',
                $this->callback(fn ($parameters) => 'weaverryan' === $parameters['user']
                    && isset($parameters['expires'])
                     // allow a small expiration offset to avoid time-sensitivity
                    && abs(time() + 1000 - $parameters['expires']) <= 1
                    && isset($parameters['hash'])
                    // make sure hash is what we expect
                    && $parameters['hash'] === $this->createSignatureHash('weaverryan', $parameters['expires'], $extraProperties)
                ),
                UrlGeneratorInterface::ABSOLUTE_URL
            )
            ->willReturn('https://example.com/login/verify?user=weaverryan&hash=abchash&expires=1654244256');

        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $lifetime = 1000;

        $loginLink = $this->createLinker([], array_keys($extraProperties))->createLoginLink(
            user: $user,
            lifetime: $lifetime,
        );

        $this->assertSame('https://example.com/login/verify?user=weaverryan&hash=abchash&expires=1654244256', $loginLink->getUrl());
    }

    public function testConsumeLoginLink()
    {
        $expires = time() + 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&hash=%s&expires=%d', $signature, $expires));

        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $linker = $this->createLinker(['max_uses' => 3]);
        $actualUser = $linker->consumeLoginLink($request);
        $this->assertEquals($user, $actualUser);

        $item = $this->expiredLinkCache->getItem(rawurlencode($signature));
        $this->assertSame(1, $item->get());
    }

    public function testConsumeLoginLinkWithExpired()
    {
        $expires = time() - 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&hash=%s&expires=%d', $signature, $expires));

        $linker = $this->createLinker(['max_uses' => 3]);
        $this->expectException(ExpiredLoginLinkException::class);
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithUserNotFound()
    {
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash&expires='.(time() + 500));

        $linker = $this->createLinker();
        $this->expectException(InvalidLoginLinkException::class);
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithDifferentSignature()
    {
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&hash=fake_hash&expires=%d', time() + 500));

        $linker = $this->createLinker();
        $this->expectException(InvalidLoginLinkException::class);
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkExceedsMaxUsage()
    {
        $expires = time() + 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&hash=%s&expires=%d', $signature, $expires));

        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $item = $this->expiredLinkCache->getItem(rawurlencode($signature));
        $item->set(3);
        $this->expiredLinkCache->save($item);

        $linker = $this->createLinker(['max_uses' => 3]);
        $this->expectException(ExpiredLoginLinkException::class);
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithMissingHash()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $this->expectException(InvalidLoginLinkException::class);
        $request = Request::create('/login/verify?user=weaverryan&expires=10000');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithMissingExpiration()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $this->expectException(InvalidLoginLinkException::class);
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithMissingUser()
    {
        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Missing "user" parameter.');
        $request = Request::create('/login/verify?hash=thehash&expires='.(time() + 500));

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithArrayUser()
    {
        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "user" parameter.');
        $request = Request::create('/login/verify?user[]=weaverryan&hash=thehash&expires='.(time() + 500));

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithArrayExpiration()
    {
        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "expires" parameter.');
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash&expires[]=1000000000');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithInvalidExpiration()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $this->expectException(InvalidLoginLinkException::class);
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash&expires=%E2%80%AA1000000000%E2%80%AC');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithOverflowingExpiration()
    {
        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "expires" parameter.');
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash&expires=99999999999999999999');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithExpirationAboveIntegerRange()
    {
        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "expires" parameter.');
        $expires = 8 === \PHP_INT_SIZE ? '9223372036854775808' : '2147483648';
        $request = Request::create('/login/verify?user=weaverryan&hash=thehash&expires='.$expires);

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithTrailingNewlineInExpiration()
    {
        $expires = time() + 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&hash=%s&expires=%d%%0A', $signature, $expires));
        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "expires" parameter.');

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkWithInvalidHash()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $this->expectException(InvalidLoginLinkException::class);
        $request = Request::create('/login/verify?user=weaverryan&hash[]=an&hash[]=array&expires=1000000000');

        $linker = $this->createLinker();
        $linker->consumeLoginLink($request);
    }

    public function testCreateLoginLinkWithExtraParameters()
    {
        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->router->expects($this->once())
            ->method('generate')
            ->with(
                'app_check_login_link_route',
                $this->callback(function ($parameters) {
                    $signed = ['hash_parameters' => 'foo,ref', 'foo' => 'bar', 'ref' => '42'];

                    return 'weaverryan' === $parameters['user']
                        && 'bar' === $parameters['foo']
                        && '42' === $parameters['ref']
                        && 'foo,ref' === $parameters['hash_parameters']
                        && $parameters['hash'] === $this->createSignatureHash('weaverryan', $parameters['expires'], ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);
                }),
                UrlGeneratorInterface::ABSOLUTE_URL
            )
            ->willReturn('https://example.com/login/verify');

        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');

        $this->createLinker()->createLoginLink($user, null, null, ['ref' => '42', 'foo' => 'bar']);
    }

    /**
     * @param scalar $value
     */
    #[DataProvider('provideExtraParameterValues')]
    public function testConsumeLoginLinkWithExtraParameters($value, string $expected)
    {
        $expires = time() + 500;
        $signed = ['hash_parameters' => 'ref', 'ref' => $value];
        $signature = $this->createSignatureHash('weaverryan', $expires, ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);

        $request = Request::create('/login/verify?'.http_build_query([
            'ref' => $value,
            'hash_parameters' => 'ref',
            'user' => 'weaverryan',
            'expires' => $expires,
            'hash' => $signature,
        ]));

        $this->assertSame($expected, $request->query->get('ref'));

        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);

        $this->assertEquals($user, $this->createLinker()->consumeLoginLink($request));
    }

    public static function provideExtraParameterValues(): iterable
    {
        yield 'string' => ['bar', 'bar'];
        yield 'zero int' => [0, '0'];
        yield 'zero string' => ['0', '0'];
        yield 'empty string' => ['', ''];
        yield 'false' => [false, '0'];
        yield 'true' => [true, '1'];
    }

    public function testConsumeLoginLinkRejectsATamperedExtraParameter()
    {
        $expires = time() + 500;
        $signed = ['hash_parameters' => 'ref', 'ref' => 'good'];
        $signature = $this->createSignatureHash('weaverryan', $expires, ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);

        $request = Request::create('/login/verify?'.http_build_query([
            'ref' => 'tampered',
            'hash_parameters' => 'ref',
            'user' => 'weaverryan',
            'expires' => $expires,
            'hash' => $signature,
        ]));

        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkRejectsAStrippedExtraParameter()
    {
        $expires = time() + 500;
        $signed = ['hash_parameters' => 'ref', 'ref' => 'good'];
        $signature = $this->createSignatureHash('weaverryan', $expires, ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);

        $request = Request::create('/login/verify?'.http_build_query([
            'hash_parameters' => 'ref',
            'user' => 'weaverryan',
            'expires' => $expires,
            'hash' => $signature,
        ]));

        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Missing "ref" parameter.');

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkRejectsAnAppendedParameterWithAnArrayValue()
    {
        $expires = time() + 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);

        $request = Request::create(\sprintf('/login/verify?user=weaverryan&expires=%d&hash=%s&hash_parameters=x&x[]=1', $expires, $signature));

        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "x" parameter.');

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkRejectsASignedParameterSentAsAnArray()
    {
        $expires = time() + 500;
        $signed = ['hash_parameters' => 'ref', 'ref' => 'good'];
        $signature = $this->createSignatureHash('weaverryan', $expires, ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);

        $request = Request::create(\sprintf('/login/verify?ref[]=evil&hash_parameters=ref&user=weaverryan&expires=%d&hash=%s', $expires, $signature));

        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "ref" parameter.');

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkRejectsAMalformedParameterName()
    {
        $expires = time() + 500;
        $signature = $this->createSignatureHash('weaverryan', $expires);

        $request = Request::create(\sprintf('/login/verify?user=weaverryan&expires=%d&hash=%s&hash_parameters=a[b&a[x]=1', $expires, $signature));

        $this->userProvider->createUser(new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash'));

        $this->expectException(InvalidLoginLinkException::class);
        $this->expectExceptionMessage('Invalid "a[b" parameter.');

        $this->createLinker()->consumeLoginLink($request);
    }

    public function testConsumeLoginLinkExposesTheVerifiedParameters()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);
        $linker = $this->createLinker();

        $expires = time() + 500;
        $signed = ['hash_parameters' => 'foo,ref', 'foo' => 'bar', 'ref' => '42'];
        $signature = $this->createSignatureHash('weaverryan', $expires, ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], $signed);

        $request = Request::create('/login/verify?'.http_build_query([
            'foo' => 'bar',
            'ref' => '42',
            'hash_parameters' => 'foo,ref',
            'user' => 'weaverryan',
            'expires' => $expires,
            'hash' => $signature,
        ]));

        $linker->consumeLoginLink($request);
        $this->assertSame(['foo' => 'bar', 'ref' => '42'], $request->attributes->get('_login_link_parameters'));

        $signature = $this->createSignatureHash('weaverryan', $expires);
        $request = Request::create(\sprintf('/login/verify?user=weaverryan&expires=%d&hash=%s', $expires, $signature));

        $linker->consumeLoginLink($request);
        $this->assertSame([], $request->attributes->get('_login_link_parameters'));
    }

    #[DataProvider('provideRejectedParameterNames')]
    public function testCreateLoginLinkRejectsReservedAndMalformedParameterNames(string $name, string $expectedMessage)
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->createLinker()->createLoginLink($user, null, null, [$name => 'value']);
    }

    public static function provideRejectedParameterNames(): iterable
    {
        yield 'user' => ['user', 'Login link parameter name "user" is reserved.'];
        yield 'expires' => ['expires', 'Login link parameter name "expires" is reserved.'];
        yield 'hash' => ['hash', 'Login link parameter name "hash" is reserved.'];
        yield 'listing' => ['hash_parameters', 'Login link parameter name "hash_parameters" is reserved.'];
        yield 'comma' => ['a,b', 'Login link parameter names must match "[A-Za-z0-9_-]+", "a,b" given.'];
        yield 'brackets' => ['a[b]', 'Login link parameter names must match "[A-Za-z0-9_-]+", "a[b]" given.'];
        yield 'dot' => ['a.b', 'Login link parameter names must match "[A-Za-z0-9_-]+", "a.b" given.'];
    }

    public function testCreateLoginLinkRejectsAnUnstringableParameterValue()
    {
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Login link parameter "ref" must be a scalar or a stringable object, "stdClass" given.');

        $this->createLinker()->createLoginLink($user, null, null, ['ref' => new \stdClass()]);
    }

    public function testLoginLinkExpiresWithTheClock()
    {
        $clock = new MockClock('2020-01-01 00:00:00 UTC');
        $user = new TestLoginLinkHandlerUser('weaverryan', 'ryan@symfonycasts.com', 'pwhash');
        $this->userProvider->createUser($user);
        $this->router = $this->createStub(UrlGeneratorInterface::class);
        $this->router->method('generate')->willReturnCallback(static fn (string $name, array $parameters) => '/login/verify?'.http_build_query($parameters));
        $linker = $this->createLinker([], ['emailProperty', 'passwordProperty'], $clock);

        $loginLink = $linker->createLoginLink($user);

        $this->assertEquals(new \DateTimeImmutable('2020-01-01 00:10:00 UTC'), $loginLink->getExpiresAt());
        $this->assertEquals($user, $linker->consumeLoginLink(Request::create($loginLink->getUrl())));

        $clock->sleep(601);

        $this->expectException(ExpiredLoginLinkException::class);
        $linker->consumeLoginLink(Request::create($loginLink->getUrl()));
    }

    private function createSignatureHash(string $username, int $expires, array $extraFields = ['emailProperty' => 'ryan@symfonycasts.com', 'passwordProperty' => 'pwhash'], array $parameters = []): string
    {
        $hasher = new SignatureHasher($this->propertyAccessor, array_keys($extraFields), 's3cret');
        $user = new TestLoginLinkHandlerUser($username, $extraFields['emailProperty'] ?? '', $extraFields['passwordProperty'] ?? '', $extraFields['lastAuthenticatedAt'] ?? null);

        return $hasher->computeSignatureHash($user, $expires, $parameters);
    }

    private function createLinker(array $options = [], array $extraProperties = ['emailProperty', 'passwordProperty'], ?ClockInterface $clock = null): LoginLinkHandler
    {
        $options = array_merge([
            'lifetime' => 600,
            'route_name' => 'app_check_login_link_route',
        ], $options);

        return new LoginLinkHandler($this->router ?? $this->createStub(UrlGeneratorInterface::class), $this->userProvider, new SignatureHasher($this->propertyAccessor, $extraProperties, 's3cret', $this->expiredLinkStorage, $options['max_uses'] ?? null, $clock), $options, $clock);
    }
}

/**
 * Runs a concurrent request the first time an item is read from the pool.
 */
class TestLoginLinkHandlerUser implements UserInterface
{
    public string $username;
    public string $emailProperty;
    public string $passwordProperty;
    public \DateTimeImmutable|string|null $lastAuthenticatedAt;

    public function __construct($username, $emailProperty, $passwordProperty, $lastAuthenticatedAt = null)
    {
        $this->username = $username;
        $this->emailProperty = $emailProperty;
        $this->passwordProperty = $passwordProperty;
        $this->lastAuthenticatedAt = $lastAuthenticatedAt;
    }

    public function getRoles(): array
    {
        return [];
    }

    public function getPassword(): string
    {
        return $this->passwordProperty;
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}

class TestLoginLinkHandlerUserProvider implements UserProviderInterface
{
    private array $users = [];

    public function createUser(TestLoginLinkHandlerUser $user): void
    {
        $this->users[$user->getUserIdentifier()] = $user;
    }

    public function loadUserByUsername($username): TestLoginLinkHandlerUser
    {
        return $this->loadUserByIdentifier($username);
    }

    public function loadUserByIdentifier(string $userIdentifier): TestLoginLinkHandlerUser
    {
        if (!isset($this->users[$userIdentifier])) {
            throw new UserNotFoundException();
        }

        return clone $this->users[$userIdentifier];
    }

    public function refreshUser(UserInterface $user): TestLoginLinkHandlerUser
    {
        return $this->users[$user->getUserIdentifier()];
    }

    public function supportsClass(string $class): bool
    {
        return TestLoginLinkHandlerUser::class === $class;
    }
}
