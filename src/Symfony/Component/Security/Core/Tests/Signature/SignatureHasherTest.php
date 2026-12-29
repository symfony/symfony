<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Signature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\Signature\ExpiredSignatureStorage;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

class SignatureHasherTest extends TestCase
{
    public function testComputeSignatureHash()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $this->assertIsString($hash);
        $this->assertNotEmpty($hash);
    }

    public function testVerifySignatureHashValid()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testVerifySignatureHashExpired()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() - 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $this->expectException(ExpiredSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, $hash);
    }

    public function testVerifySignatureHashInvalid()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, 'invalid-hash');
    }

    public function testVerifySignatureHashChangedPropertyInvalidates()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $userWithNewPassword = new TestSignatureUser('john', 'new-password');

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($userWithNewPassword, $expires, $hash);
    }

    public function testComputeSignatureHashWithDateTimeProperty()
    {
        $date = new \DateTimeImmutable('2024-01-15 10:30:00');
        $user = new TestSignatureUserWithDate('john', $date);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['createdAt'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testComputeSignatureHashWithEnumProperty()
    {
        $user = new TestSignatureUserWithEnum('john', TestUserStatus::Active);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['status'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testComputeSignatureHashWithBackedEnumProperty()
    {
        $user = new TestSignatureUserWithBackedEnum('john', TestUserRole::Admin);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['role'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testEnumPropertyChangeInvalidatesSignature()
    {
        $user = new TestSignatureUserWithEnum('john', TestUserStatus::Active);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['status'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $userWithNewStatus = new TestSignatureUserWithEnum('john', TestUserStatus::Inactive);

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($userWithNewStatus, $expires, $hash);
    }

    public function testBackedEnumPropertyChangeInvalidatesSignature()
    {
        $user = new TestSignatureUserWithBackedEnum('john', TestUserRole::Admin);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['role'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $userWithNewRole = new TestSignatureUserWithBackedEnum('john', TestUserRole::User);

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($userWithNewRole, $expires, $hash);
    }

    public function testComputeSignatureHashWithStringableProperty()
    {
        $stringable = new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable-value';
            }
        };
        $user = new TestSignatureUserWithStringable('john', $stringable);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['data'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testComputeSignatureHashWithNullProperty()
    {
        $user = new TestSignatureUserWithNullable('john', null);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['optionalValue'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testComputeSignatureHashWithInvalidPropertyThrows()
    {
        $user = new TestSignatureUserWithArray('john', ['invalid']);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['data'], 'secret');

        $expires = time() + 3600;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must return a value that can be cast to a string');
        $hasher->computeSignatureHash($user, $expires);
    }

    public function testAcceptSignatureHashValid()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->acceptSignatureHash('john', $expires, $hash);

        $this->addToAssertionCount(1);
    }

    public function testAcceptSignatureHashWithParameters()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires, ['foo' => 'bar']);

        $hasher->acceptSignatureHash('john', $expires, $hash, ['foo' => 'bar']);

        $this->expectException(InvalidSignatureException::class);
        $hasher->acceptSignatureHash('john:'.base64_encode('foo').'_'.base64_encode('bar'), $expires, $hash);
    }

    public function testAcceptSignatureHashRejectsParametersReadFromTheIdentifier()
    {
        $user = new TestSignatureUser('john:'.base64_encode('foo').'_'.base64_encode('bar'), 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret');

        $expires = time() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $this->expectException(InvalidSignatureException::class);
        $hasher->acceptSignatureHash('john', $expires, $hash, ['foo' => 'bar']);
    }

    public function testAcceptSignatureHashExpired()
    {
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], 'secret');

        $expires = time() - 3600;

        $this->expectException(ExpiredSignatureException::class);
        $this->expectExceptionMessage('Signature has expired.');
        $hasher->acceptSignatureHash('john', $expires, 'any-hash');
    }

    public function testAcceptSignatureHashInvalid()
    {
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], 'secret');

        $expires = time() + 3600;

        $this->expectException(InvalidSignatureException::class);
        $hasher->acceptSignatureHash('john', $expires, 'invalid-hash');
    }

    public function testAcceptSignatureHashExpiresWithTheClock()
    {
        $clock = new MockClock('2020-01-01 00:00:00 UTC');
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret', null, null, $clock);

        $expires = $clock->now()->getTimestamp() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->acceptSignatureHash('john', $expires, $hash);

        $clock->sleep(3601);

        $this->expectException(ExpiredSignatureException::class);
        $hasher->acceptSignatureHash('john', $expires, $hash);
    }

    public function testVerifySignatureHashExpiresWithTheClock()
    {
        $clock = new MockClock('2020-01-01 00:00:00 UTC');
        $user = new TestSignatureUser('john', 'my-password');
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'secret', null, null, $clock);

        $expires = $clock->now()->getTimestamp() + 3600;
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->verifySignatureHash($user, $expires, $hash);

        $clock->sleep(3601);

        $this->expectException(ExpiredSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, $hash);
    }

    public function testConstructorThrowsOnEmptySecret()
    {
        $this->expectException(\Symfony\Component\Security\Core\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], '');
    }

    #[TestWith([[]])]
    #[TestWith([['secret', '']])]
    public function testConstructorThrowsOnEmptySecretInAList(array $secrets)
    {
        $this->expectException(\Symfony\Component\Security\Core\Exception\InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], $secrets);
    }

    public function testComputeSignatureHashWithTheFirstOfSeveralSecrets()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $expires = time() + 3600;
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']);

        $this->assertSame((new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'new-secret'))->computeSignatureHash($user, $expires), $hasher->computeSignatureHash($user, $expires));
    }

    public function testVerifySignatureHashWithAnyOfSeveralSecrets()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $expires = time() + 3600;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'old-secret'))->computeSignatureHash($user, $expires, ['foo' => 'bar']);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']);

        $hasher->verifySignatureHash($user, $expires, $hash, ['foo' => 'bar']);
        $hasher->acceptSignatureHash('john', $expires, $hash, ['foo' => 'bar']);

        $this->addToAssertionCount(2);
    }

    public function testVerifySignatureHashOfAPurposeWithAnyOfSeveralSecrets()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $expires = time() + 3600;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'old-secret', purpose: 'login_link'))->computeSignatureHash($user, $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret'], purpose: 'login_link');

        $hasher->verifySignatureHash($user, $expires, $hash);
        $hasher->acceptSignatureHash('john', $expires, $hash);

        $this->expectException(InvalidSignatureException::class);
        (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']))->verifySignatureHash($user, $expires, $hash);
    }

    public function testVerifySignatureHashRejectsAHashFromAnotherSecret()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $expires = time() + 3600;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'other-secret'))->computeSignatureHash($user, $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']);

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, $hash);
    }

    public function testAcceptSignatureHashRejectsAHashFromAnotherSecret()
    {
        $user = new TestSignatureUser('john', 'my-password');
        $expires = time() + 3600;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'other-secret'))->computeSignatureHash($user, $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']);

        $this->expectException(InvalidSignatureException::class);
        $hasher->acceptSignatureHash('john', $expires, $hash);
    }

    public function testVerifySignatureHashFromAPreviousSecretRejectsAChangedProperty()
    {
        $expires = time() + 3600;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'old-secret'))->computeSignatureHash(new TestSignatureUser('john', 'my-password'), $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], ['new-secret', 'old-secret']);

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash(new TestSignatureUser('john', 'new-password'), $expires, $hash);
    }

    public function testVerifySignatureHashRejectsAConcurrentUsageBeyondMaxUses()
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = time() + 500;
        $hasher = null;
        $hash = null;

        // the same hash is verified a second time while the first verification reads the usage counter
        $cache = new ConcurrentUsageCache(new ArrayAdapter(), static function () use (&$hasher, &$hash, $user, $expires) {
            $hasher->verifySignatureHash($user, $expires, $hash);
        });
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', new ExpiredSignatureStorage($cache, 360), 1);
        $hash = $hasher->computeSignatureHash($user, $expires);

        $this->expectException(ExpiredSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, $hash);
    }

    #[Group('time-sensitive')]
    #[TestWith([600, 601])]
    #[TestWith([86400, 86401])]
    #[TestWith([60, 600])]
    public function testVerifySignatureHashCountsUsagesUntilTheSignatureExpires(int $validity, int $counterLifetime)
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = ClockMock::time() + $validity;

        // the counter is kept during the second the signature expires at, since the signature is still valid then, and at least for the configured lifetime
        $item = $this->createMock(CacheItemInterface::class);
        $item->expects($this->once())->method('expiresAfter')->with($counterLifetime);

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->expects($this->once())->method('save')->with($item);

        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', new ExpiredSignatureStorage($cache, 600), 1);
        $hasher->verifySignatureHash($user, $expires, $hasher->computeSignatureHash($user, $expires));
    }

    #[DataProvider('provideHashersOfDifferentPurposes')]
    public function testHashOfAnotherPurposeIsRejected(string $signingPurpose, string $verifyingPurpose)
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = time() + 500;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', purpose: $signingPurpose))->computeSignatureHash($user, $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', purpose: $verifyingPurpose);

        try {
            $hasher->acceptSignatureHash('john', $expires, $hash);
            $this->fail('The hash should have been rejected.');
        } catch (InvalidSignatureException $e) {
        }

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash($user, $expires, $hash);
    }

    public static function provideHashersOfDifferentPurposes(): iterable
    {
        yield ['', 'login_link'];
        yield ['login_link', ''];
        yield ['login_link', 'other'];
    }

    public function testHashOfTheSamePurposeIsAccepted()
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = time() + 500;
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', purpose: 'login_link');
        $hash = $hasher->computeSignatureHash($user, $expires);

        $hasher->acceptSignatureHash('john', $expires, $hash);
        $hasher->verifySignatureHash($user, $expires, $hash);
        $this->addToAssertionCount(1);
    }

    public function testHashLongerThanTwoHalvesIsRejected()
    {
        $expires = time() + 500;
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret');
        $hash = $hasher->computeSignatureHash(new InMemoryUser('2147483647:john', 'pa$$word'), $expires);

        $this->expectException(InvalidSignatureException::class);
        $hasher->acceptSignatureHash('john', 2147483647, $hash.':'.$expires);
    }

    public function testSecondHalfOfTheHashDependsOnTheSecret()
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = time() + 500;
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret'))->computeSignatureHash($user, $expires);
        $otherHash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 'other'))->computeSignatureHash($user, $expires);

        $this->assertNotSame(substr($hash, 44), substr($otherHash, 44));
        $this->assertNotSame(strtr(base64_encode(hash('sha256', ':'.base64_encode('pa$$word'), true)), '+/=', '-_~'), substr($hash, 44));
    }

    public function testHashWithAnUnkeyedSecondHalfIsAccepted()
    {
        $user = new InMemoryUser('john', 'pa$$word');
        $expires = time() + 500;
        $fieldsHash = strtr(base64_encode(hash('sha256', ':'.base64_encode('pa$$word'), true)), '+/=', '-_~');
        $hash = strtr(base64_encode(hash_hmac('sha256', $fieldsHash.':'.$expires.':john', 's3cret', true)), '+/=', '-_~').$fieldsHash;
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret');

        $hasher->acceptSignatureHash('john', $expires, $hash);
        $hasher->verifySignatureHash($user, $expires, $hash);
        $this->addToAssertionCount(1);

        $this->expectException(InvalidSignatureException::class);
        $hasher->verifySignatureHash(new InMemoryUser('john', 'other'), $expires, $hash);
    }
}

enum TestUserStatus
{
    case Active;
    case Inactive;
    case Pending;
}

enum TestUserRole: string
{
    case Admin = 'admin';
    case User = 'user';
    case Guest = 'guest';
}

class TestSignatureUser implements UserInterface
{
    public function __construct(
        private string $username,
        private string $password,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getPassword(): string
    {
        return $this->password;
    }
}

class TestSignatureUserWithDate implements UserInterface
{
    public function __construct(
        private string $username,
        private \DateTimeInterface $createdAt,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }
}

class TestSignatureUserWithEnum implements UserInterface
{
    public function __construct(
        private string $username,
        private TestUserStatus $status,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getStatus(): TestUserStatus
    {
        return $this->status;
    }
}

class TestSignatureUserWithBackedEnum implements UserInterface
{
    public function __construct(
        private string $username,
        private TestUserRole $role,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getRole(): TestUserRole
    {
        return $this->role;
    }
}

class TestSignatureUserWithStringable implements UserInterface
{
    public function __construct(
        private string $username,
        private \Stringable $data,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getData(): \Stringable
    {
        return $this->data;
    }
}

class TestSignatureUserWithNullable implements UserInterface
{
    public function __construct(
        private string $username,
        private ?string $optionalValue,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getOptionalValue(): ?string
    {
        return $this->optionalValue;
    }
}

class TestSignatureUserWithArray implements UserInterface
{
    public function __construct(
        private string $username,
        private array $data,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getData(): array
    {
        return $this->data;
    }
}

class ConcurrentUsageCache implements CacheItemPoolInterface
{
    private $pool;
    private $concurrentUsage;

    public function __construct(CacheItemPoolInterface $pool, callable $concurrentUsage)
    {
        $this->pool = $pool;
        $this->concurrentUsage = \Closure::fromCallable($concurrentUsage);
    }

    public function getItem($key): CacheItemInterface
    {
        if ($concurrentUsage = $this->concurrentUsage) {
            $this->concurrentUsage = null;
            $concurrentUsage();
        }

        return $this->pool->getItem($key);
    }

    public function getItems(array $keys = []): iterable
    {
        return $this->pool->getItems($keys);
    }

    public function hasItem($key): bool
    {
        return $this->pool->hasItem($key);
    }

    public function clear(): bool
    {
        return $this->pool->clear();
    }

    public function deleteItem($key): bool
    {
        return $this->pool->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->pool->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        return $this->pool->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->pool->commit();
    }
}
