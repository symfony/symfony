<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\AccessToken\AccessToken;
use Symfony\Component\AccessToken\AccessTokenManager;
use Symfony\Component\AccessToken\Exception\TokenFetchException;
use Symfony\Component\AccessToken\Exception\TokenLockException;
use Symfony\Component\AccessToken\Exception\TransientTokenFetchException;
use Symfony\Component\AccessToken\TokenFetcherInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

class AccessTokenManagerTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $cache;
    private LockFactory $lockFactory;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-01 00:00:00 UTC');
        $this->cache = new ArrayAdapter(0, false, 0, 0, $this->clock);
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testWaitingCallerReusesTheReplacementToken()
    {
        $expiresAt = $this->clock->now()->modify('+1 minute');
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->exactly(2))
            ->method('fetch')
            ->willReturn(new AccessToken('original', $expiresAt), new AccessToken('replacement', $expiresAt));

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $rejectedToken = $manager->getToken();

        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(true)->willReturnCallback(static function () use ($manager, $rejectedToken): bool {
            $manager->renewAfterRejection($rejectedToken);

            return true;
        });
        $lock->expects($this->once())->method('release');
        $lockFactory = $this->createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $waitingManager = new AccessTokenManager($fetcher, $this->cache, $lockFactory, 'issuer', 30, $this->clock);

        $this->assertSame('replacement', $waitingManager->renewAfterRejection($rejectedToken)->getValue());
    }

    public function testTransientFailureOnlyReusesTheTokenBeforeExpiration()
    {
        $token = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($calls = $this->exactly(3))
            ->method('fetch')
            ->willReturnCallback(function () use ($calls, $token): AccessToken {
                if (1 === $calls->numberOfInvocations()) {
                    return $token;
                }

                if (3 === $calls->numberOfInvocations()) {
                    $this->clock->sleep(1);
                }

                throw new TransientTokenFetchException();
            });

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep(29);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep(1);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep(29);
        $this->expectException(TransientTokenFetchException::class);
        $manager->getToken();
    }

    #[DataProvider('provideRetryDelays')]
    public function testTransientFailureDelaysTheNextFetch(?int $retryAfter, int $delay)
    {
        $token = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $replacement = new AccessToken('replacement', $this->clock->now()->modify('+2 minutes'));
        $failure = new TransientTokenFetchException('', 0, null, null === $retryAfter ? null : $this->clock->now()->modify('+'.(30 + $retryAfter).' seconds'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($calls = $this->exactly(3))
            ->method('fetch')
            ->willReturnCallback(static fn () => match ($calls->numberOfInvocations()) {
                1 => $token,
                2 => throw $failure,
                3 => $replacement,
            });

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep(30);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep($delay - 1);
        $this->assertSame('original', $manager->getToken()->getValue());

        $this->clock->sleep(1);
        $this->assertSame('replacement', $manager->getToken()->getValue());
    }

    public static function provideRetryDelays(): iterable
    {
        yield 'default delay' => [null, 5];
        yield 'issuer delay' => [12, 12];
        yield 'delay bounded by expiration' => [60, 30];
    }

    public function testFetchedTokenCanExpireDuringTheCacheWrite()
    {
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->once())->method('fetch')->willReturn(new AccessToken('issued', $this->clock->now()->modify('+1 second')));
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturnCallback($this->cache->getItem(...));
        $cache->method('save')->willReturnCallback(function (CacheItemInterface $item): bool {
            $this->clock->sleep(2);

            return $this->cache->save($item);
        });

        $manager = new AccessTokenManager($fetcher, $cache, $this->lockFactory, 'issuer', 30, $this->clock);

        $this->expectException(TokenFetchException::class);
        $this->expectExceptionMessage('The access token expired during renewal.');
        $manager->getToken();
    }

    public function testPreservesTheFetchFailureWhenTheCachedTokenExpiresDuringRelease()
    {
        $token = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $failure = new TransientTokenFetchException('Rate limit reached.', 429, null, $this->clock->now()->modify('+2 minutes'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($calls = $this->exactly(2))
            ->method('fetch')
            ->willReturnCallback(static fn () => 1 === $calls->numberOfInvocations() ? $token : throw $failure);

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $this->assertSame($token, $manager->getToken());
        $this->clock->sleep(59);

        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('delete')->willReturnCallback(function (): void {
            $this->clock->sleep(1);
        });
        $manager = new AccessTokenManager($fetcher, $this->cache, new LockFactory($store), 'issuer', 30, $this->clock);

        try {
            $manager->getToken();
            $this->fail('An expired token must not be returned.');
        } catch (TransientTokenFetchException $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testFailedRenewalDoesNotMakeARejectedTokenUsableAgain()
    {
        $token = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($calls = $this->exactly(3))
            ->method('fetch')
            ->willReturnCallback(static fn () => 2 === $calls->numberOfInvocations() ? throw new TransientTokenFetchException() : $token);

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $rejectedToken = $manager->getToken();

        try {
            $manager->renewAfterRejection($rejectedToken);
            $this->fail('A failed renewal must not return a rejected access token.');
        } catch (TransientTokenFetchException) {
            $this->expectException(TokenFetchException::class);
            $this->expectExceptionMessage('The token fetcher returned the rejected access token.');
            $manager->getToken();
        }
    }

    #[DataProvider('provideRejectionTimings')]
    public function testRejectionSurvivesAReplacementUntilTheRejectedTokenExpires(bool $alreadyRenewed)
    {
        $original = new AccessToken('original', $this->clock->now()->modify('+2 minutes'));
        $replacement = new AccessToken('replacement', $this->clock->now()->modify('+110 seconds'));
        $reissued = new AccessToken('original', $this->clock->now()->modify('+3 minutes'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->exactly(4))->method('fetch')->willReturn($original, $replacement, $original, $reissued);

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $rejected = $manager->getToken();
        if ($alreadyRenewed) {
            $this->clock->sleep(90);
            $this->assertSame($replacement, $manager->getToken());
        }
        $this->assertSame('replacement', $manager->renewAfterRejection($rejected)->getValue());

        $this->clock->sleep($alreadyRenewed ? 20 : 110);

        try {
            $manager->getToken();
            $this->fail('The original token is still rejected.');
        } catch (TokenFetchException $e) {
            $this->assertSame('The token fetcher returned the rejected access token.', $e->getMessage());
        }

        $this->clock->sleep(10);
        $this->assertSame($reissued, $manager->getToken());
    }

    public static function provideRejectionTimings(): iterable
    {
        yield 'rejection triggers renewal' => [false];
        yield 'rejection arrives after renewal' => [true];
    }

    #[DataProvider('provideRejectionTimings')]
    public function testRejectionKeepsTheLatestKnownExpiration(bool $alreadyRenewed)
    {
        $original = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $laterRejection = new AccessToken('original', $this->clock->now()->modify('+2 minutes'));
        $replacement = new AccessToken('replacement', $this->clock->now()->modify('+80 seconds'));
        $reissued = new AccessToken('original', $this->clock->now()->modify('+3 minutes'));
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->exactly(3))->method('fetch')->willReturn($original, $replacement, $reissued);

        $manager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $manager->getToken();
        if ($alreadyRenewed) {
            $manager->renewAfterRejection($original);
        }
        $this->assertSame('replacement', $manager->renewAfterRejection($laterRejection)->getValue());
        $this->clock->sleep(80);

        $this->expectException(TokenFetchException::class);
        $this->expectExceptionMessage('The token fetcher returned the rejected access token.');
        $manager->getToken();
    }

    public function testAcceptsAReissuedTokenWhenTheCachedRejectionExpiresDuringFetch()
    {
        $cacheClock = new MockClock($this->clock->now());
        $cache = new ArrayAdapter(0, false, 0, 0, $cacheClock);
        $original = new AccessToken('original', $this->clock->now()->modify('+1 minute'));
        $reissued = new AccessToken('original', $this->clock->now()->modify('+2 minutes'));
        $failure = new TransientTokenFetchException();
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($calls = $this->exactly(3))
            ->method('fetch')
            ->willReturnCallback(function () use ($calls, $original, $failure, $reissued): AccessToken {
                if (1 === $calls->numberOfInvocations()) {
                    return $original;
                }

                if (2 === $calls->numberOfInvocations()) {
                    throw $failure;
                }

                $this->clock->sleep(1);

                return $reissued;
            });

        $manager = new AccessTokenManager($fetcher, $cache, $this->lockFactory, 'issuer', 30, $this->clock);
        $rejectedToken = $manager->getToken();

        try {
            $manager->renewAfterRejection($rejectedToken);
            $this->fail('The renewal must propagate the fetch failure.');
        } catch (TransientTokenFetchException $e) {
            $this->assertSame($failure, $e);
        }

        $this->clock->sleep(59);
        $cacheClock->sleep(59);

        $this->assertSame($reissued, $manager->getToken());
    }

    public function testDoesNotCacheTheTokenIfTheRenewalLockExpires()
    {
        $expiresAt = $this->clock->now()->modify('+1 minute');
        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->exactly(2))
            ->method('fetch')
            ->willReturn(new AccessToken('discarded', $expiresAt), new AccessToken('replacement', $expiresAt));

        $lock = $this->createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->method('isExpired')->willReturn(true);
        $lockFactory = $this->createStub(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $manager = new AccessTokenManager($fetcher, $this->cache, $lockFactory, 'issuer', 30, $this->clock);
        $anotherManager = new AccessTokenManager($fetcher, $this->cache, $this->lockFactory, 'issuer', 30, $this->clock);

        $this->expectException(TokenLockException::class);

        try {
            $manager->getToken();
        } finally {
            $this->assertSame('replacement', $anotherManager->getToken()->getValue());
        }
    }

    public function testAttemptsToReleaseTheLockWhenAcquisitionFailsAfterStoringIt()
    {
        $store = $this->createMock(PersistingStoreInterface::class);
        $store->method('putOffExpiration')->willThrowException(new \RuntimeException('Could not set the lock TTL.'));
        $store->expects($this->once())->method('delete')->willThrowException(new \RuntimeException('Lock store unavailable.'));

        $fetcher = $this->createMock(TokenFetcherInterface::class);
        $fetcher->expects($this->never())->method('fetch');
        $manager = new AccessTokenManager($fetcher, $this->cache, new LockFactory($store), 'issuer', 30, $this->clock);

        $this->expectException(TokenLockException::class);
        $this->expectExceptionMessage('Could not acquire the access token renewal lock.');
        $manager->getToken();
    }

    #[DataProvider('provideLockReleaseFailures')]
    public function testReportsTheExpectedExceptionWhenLockReleaseFails(bool $fetchFails)
    {
        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('delete')->willThrowException(new \RuntimeException('Lock store unavailable.'));
        $store->method('exists')->willReturn(true);

        $fetcher = $this->createStub(TokenFetcherInterface::class);
        if ($fetchFails) {
            $fetcher->method('fetch')->willThrowException(new TransientTokenFetchException());
            $this->expectException(TransientTokenFetchException::class);
        } else {
            $fetcher->method('fetch')->willReturn(new AccessToken('issued', $this->clock->now()->modify('+1 minute')));
            $this->expectException(TokenLockException::class);
        }

        $manager = new AccessTokenManager($fetcher, $this->cache, new LockFactory($store), 'issuer', 30, $this->clock);
        $manager->getToken();
    }

    public static function provideLockReleaseFailures(): iterable
    {
        yield 'fetch succeeds' => [false];
        yield 'fetch fails' => [true];
    }
}
