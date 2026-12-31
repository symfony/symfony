<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\Security\RememberMe;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Security\RememberMe\DoctrineTokenProvider;
use Symfony\Component\Security\Core\Authentication\RememberMe\PersistentToken;
use Symfony\Component\Security\Core\Exception\TokenNotFoundException;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineTokenProviderTest extends TestCase
{
    private string $defaultTimezone;

    protected function setUp(): void
    {
        // the lastUsed column has no timezone: in a timezone with DST, its value is ambiguous during the repeated hour
        $this->defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
    }

    public function testCreateNewToken()
    {
        $provider = $this->bootstrapProvider();

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);

        $this->assertEquals($provider->loadTokenBySeries('someSeries'), $token);
    }

    public function testLoadTokenBySeriesThrowsNotFoundException()
    {
        $provider = $this->bootstrapProvider();

        $this->expectException(TokenNotFoundException::class);
        $provider->loadTokenBySeries('someSeries');
    }

    public function testUpdateToken()
    {
        $provider = $this->bootstrapProvider();

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }

        $provider->createNewToken($token);
        $provider->updateToken('someSeries', 'newValue', $lastUsed = new \DateTime('2014-06-26T22:03:46'));
        $token = $provider->loadTokenBySeries('someSeries');

        $this->assertEquals('newValue', $token->getTokenValue());
        $this->assertEquals($token->getLastUsed(), $lastUsed);
    }

    public function testDeleteToken()
    {
        $provider = $this->bootstrapProvider();
        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', 'someSeries', 'tokenValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);
        $provider->deleteTokenBySeries('someSeries');

        $this->expectException(TokenNotFoundException::class);

        $provider->loadTokenBySeries('someSeries');
    }

    public function testVerifyOutdatedTokenAfterParallelRequest()
    {
        $provider = $this->bootstrapProvider();
        $series = base64_encode(random_bytes(64));
        $oldValue = 'oldValue';
        $newValue = 'newValue';

        // setup existing token
        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);

        // new request comes in requiring remember-me auth, which updates the token
        $provider->updateExistingToken($token, $newValue, new \DateTimeImmutable('-5 seconds'));
        $provider->updateToken($series, $newValue, new \DateTime('-5 seconds'));

        // parallel request comes in with the old remember-me cookie and session, which also requires reauth
        $token = $provider->loadTokenBySeries($series);
        $this->assertEquals($newValue, $token->getTokenValue());

        // new token is valid
        $this->assertTrue($provider->verifyToken($token, $newValue));
        // old token is still valid
        $this->assertTrue($provider->verifyToken($token, $oldValue));
    }

    public function testVerifyOutdatedTokenAfterParallelRequestFailsAfter60Seconds()
    {
        $provider = $this->bootstrapProvider();
        $series = base64_encode(random_bytes(64));
        $oldValue = 'oldValue';
        $newValue = 'newValue';

        // setup existing token
        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);

        // new request comes in requiring remember-me auth, which updates the token
        $provider->updateExistingToken($token, $newValue, new \DateTimeImmutable('-61 seconds'));
        $provider->updateToken($series, $newValue, new \DateTime('-5 seconds'));

        // parallel request comes in with the old remember-me cookie and session, which also requires reauth
        $token = $provider->loadTokenBySeries($series);
        $this->assertEquals($newValue, $token->getTokenValue());

        // new token is valid
        $this->assertTrue($provider->verifyToken($token, $newValue));
        // old token is not valid anymore after 60 seconds
        $this->assertFalse($provider->verifyToken($token, $oldValue));
    }

    public function testVerifyOutdatedTokenAfterParallelRequestWithASeriesGeneratedByTheHandler()
    {
        $provider = $this->bootstrapProvider();
        // the series generated by PersistentRememberMeHandler carry no base64 padding
        $series = strtr(base64_encode(random_bytes(33)), '+/=', '-_~');
        $oldValue = 'oldValue';
        $newValue = 'newValue';

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, $oldValue, new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);

        $provider->updateExistingToken($token, $newValue, new \DateTimeImmutable('-5 seconds'));
        $provider->updateToken($series, $newValue, new \DateTime('-5 seconds'));

        $token = $provider->loadTokenBySeries($series);
        $this->assertTrue($provider->verifyToken($token, $newValue));
        $this->assertTrue($provider->verifyToken($token, $oldValue));
    }

    public function testUpdateExistingTokenWhileAParallelRequestUpdatesTheSameToken()
    {
        $connection = $this->bootstrapConnection();
        $provider = new DoctrineTokenProvider($connection);
        $series = strtr(base64_encode(random_bytes(33)), '+/=', '-_~');

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);

        // the parallel request stores its copy of the token right before this one does
        $slowConnection = $this->createStub(Connection::class);
        $slowConnection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params, array $types) use ($connection, $provider, $token) {
            if (str_starts_with($sql, 'INSERT')) {
                $provider->updateExistingToken($token, 'parallelValue', new \DateTimeImmutable('-5 seconds'));
            }

            return $connection->executeStatement($sql, $params, $types);
        });

        $slowProvider = new DoctrineTokenProvider($slowConnection);
        $slowProvider->updateExistingToken($token, 'newValue', new \DateTimeImmutable('-5 seconds'));
        $slowProvider->updateToken($series, 'newValue', new \DateTime('-5 seconds'));

        $token = $provider->loadTokenBySeries($series);
        $this->assertTrue($provider->verifyToken($token, 'newValue'));
        $this->assertTrue($provider->verifyToken($token, 'oldValue'));
    }

    public function testUpdateExistingTokenReplacesTheCopyOfAnOlderToken()
    {
        $provider = $this->bootstrapProvider();
        $series = strtr(base64_encode(random_bytes(33)), '+/=', '-_~');

        foreach (['value1', 'value2', 'value3'] as $i => $value) {
            if (method_exists(PersistentToken::class, 'getClass')) {
                $token = new PersistentToken('someClass', 'someUser', $series, $value, new \DateTimeImmutable('2013-01-26T18:23:51'), false);
            } else {
                $token = new PersistentToken('someUser', $series, $value, new \DateTimeImmutable('2013-01-26T18:23:51'));
            }

            if (!$i) {
                $provider->createNewToken($token);
            }
            $provider->updateExistingToken($token, 'value'.($i + 2), new \DateTimeImmutable('-5 seconds'));
            $provider->updateToken($series, 'value'.($i + 2), new \DateTime('-5 seconds'));
        }

        $token = $provider->loadTokenBySeries($series);
        $this->assertTrue($provider->verifyToken($token, 'value4'));
        $this->assertTrue($provider->verifyToken($token, 'value3'));
        $this->assertFalse($provider->verifyToken($token, 'value2'));
    }

    #[DataProvider('provideSeriesAndCopySeries')]
    public function testOutdatedTokenCannotBeUsedWithTheSeriesOfItsCopy(string $series, string $copySeries)
    {
        $provider = $this->bootstrapProvider();

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);
        $provider->updateExistingToken($token, 'newValue', new \DateTimeImmutable('-5 seconds'));
        $provider->updateToken($series, 'newValue', new \DateTime('-5 seconds'));

        $copy = $provider->loadTokenBySeries($copySeries);

        $this->assertFalse($provider->verifyToken($copy, 'oldValue'));
    }

    #[DataProvider('provideSeriesAndCopySeries')]
    public function testDeleteTokenAlsoDeletesTheCopyOfTheOutdatedToken(string $series, string $copySeries)
    {
        $provider = $this->bootstrapProvider();

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'), false);
        } else {
            $token = new PersistentToken('someUser', $series, 'oldValue', new \DateTimeImmutable('2013-01-26T18:23:51'));
        }
        $provider->createNewToken($token);
        $provider->updateExistingToken($token, 'newValue', new \DateTimeImmutable('-5 seconds'));
        $provider->updateToken($series, 'newValue', new \DateTime('-5 seconds'));
        $provider->deleteTokenBySeries($series);

        $this->expectException(TokenNotFoundException::class);

        $provider->loadTokenBySeries($copySeries);
    }

    public static function provideSeriesAndCopySeries(): iterable
    {
        $series = base64_encode(random_bytes(64));
        yield 'series created before Symfony 5.4.19' => [$series, preg_replace('{=+$}', '_', $series)];

        $series = strtr(base64_encode(random_bytes(33)), '+/=', '-_~');
        yield 'series generated by the handler' => [$series, $series.'_'];
    }

    #[DataProvider('provideSeriesGeneratedByTheHandler')]
    public function testVerifyTokenAcceptsTheSeriesGeneratedByTheHandler(string $series)
    {
        $provider = $this->bootstrapProvider();

        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, 'tokenValue', new \DateTimeImmutable(), false);
        } else {
            $token = new PersistentToken('someUser', $series, 'tokenValue', new \DateTimeImmutable());
        }
        $provider->createNewToken($token);

        $this->assertTrue($provider->verifyToken($provider->loadTokenBySeries($series), 'tokenValue'));
    }

    public static function provideSeriesGeneratedByTheHandler(): iterable
    {
        yield 'current format' => [strtr(base64_encode(random_bytes(33)), '+/=', '-_~')];
        yield 'format before Symfony 5.4.19' => [base64_encode(random_bytes(64))];
    }

    #[DataProvider('provideSeriesNotGeneratedByTheHandler')]
    public function testVerifyTokenRefusesTheSeriesNotGeneratedByTheHandler(string $series)
    {
        $provider = $this->bootstrapProvider();

        // Stands for the row of a copy that the collation of the series column could match
        if (method_exists(PersistentToken::class, 'getClass')) {
            $token = new PersistentToken('someClass', 'someUser', $series, 'tokenValue', new \DateTimeImmutable(), false);
        } else {
            $token = new PersistentToken('someUser', $series, 'tokenValue', new \DateTimeImmutable());
        }
        $provider->createNewToken($token);

        $this->assertFalse($provider->verifyToken($provider->loadTokenBySeries($series), 'tokenValue'));
    }

    public static function provideSeriesNotGeneratedByTheHandler(): iterable
    {
        $series = strtr(base64_encode(random_bytes(33)), '+/=', '-_~');
        yield 'copy followed by a space' => [$series.'_ '];
        yield 'copy with an accented letter' => ['é'.substr($series, 1).'_'];
        yield 'copy of a copy' => [$series.'__'];
        yield 'series followed by a newline' => [$series."\n"];

        $series = preg_replace('{=+$}', '_', base64_encode(random_bytes(64)));
        yield 'copy of a series created before Symfony 5.4.19, followed by a space' => [$series.' '];
        yield 'copy of a series created before Symfony 5.4.19, with an accented letter' => ['é'.substr($series, 1)];
    }

    private function bootstrapProvider(): DoctrineTokenProvider
    {
        return new DoctrineTokenProvider($this->bootstrapConnection());
    }

    protected function bootstrapConnection(): Connection
    {
        $config = ORMSetup::createConfiguration(true);
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $config->setLazyGhostObjectEnabled(true);

        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ], $config);
        $connection->executeStatement(<<< 'SQL'
            CREATE TABLE rememberme_token (
                series   char(88)     UNIQUE PRIMARY KEY NOT NULL,
                value    char(88)     NOT NULL,
                lastUsed datetime     NOT NULL,
                class    varchar(100) NOT NULL,
                username varchar(200) NOT NULL
            );
            SQL
        );

        return $connection;
    }
}
