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
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\Signature\ExpiredSignatureStorage;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\User\InMemoryUser;

class SignatureHasherTest extends TestCase
{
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
        $hash = (new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', null, null, $signingPurpose))->computeSignatureHash($user, $expires);
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', null, null, $verifyingPurpose);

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
        $hasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), ['password'], 's3cret', null, null, 'login_link');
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
