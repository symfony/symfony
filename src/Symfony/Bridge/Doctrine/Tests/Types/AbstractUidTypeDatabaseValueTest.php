<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\Types;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\ConversionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Types\AbstractUidType;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV4;
use Symfony\Component\Uid\UuidV7;

final class AbstractUidTypeDatabaseValueTest extends TestCase
{
    private const DUMMY_UUID_V4 = '826653e7-538c-427e-9fcd-7d95089068d7';

    #[DataProvider('providePlatforms')]
    public function testConvertToDatabaseValueRejectsUidObjectThatCannotBeReadBack(AbstractPlatform $platform)
    {
        $this->expectException(ConversionException::class);

        $this->createUserIdType()->convertToDatabaseValue(new UuidV4(self::DUMMY_UUID_V4), $platform);
    }

    #[DataProvider('providePlatforms')]
    public function testConvertToDatabaseValueRejectsStringThatTheUidClassCannotRead(AbstractPlatform $platform)
    {
        $this->expectException(ConversionException::class);

        $this->createUserIdType()->convertToDatabaseValue(self::DUMMY_UUID_V4, $platform);
    }

    #[DataProvider('providePlatforms')]
    public function testConvertToDatabaseValueAcceptsInstanceOfTheUidClass(AbstractPlatform $platform)
    {
        $uid = new DummyUuidV7();

        $stored = $this->createUserIdType()->convertToDatabaseValue($uid, $platform);
        $loaded = $this->createUserIdType()->convertToPHPValue($stored, $platform);

        $this->assertSame($this->expectedDatabaseValue($uid, $platform), $stored);
        $this->assertInstanceOf(DummyUuidV7::class, $loaded);
        $this->assertSame($uid->toRfc4122(), $loaded->toRfc4122());
    }

    #[DataProvider('providePlatforms')]
    public function testConvertToDatabaseValueAcceptsParentUuidThatTheUidClassCanRead(AbstractPlatform $platform)
    {
        $uid = new UuidV7();
        $type = $this->createUserIdType();

        $stored = $type->convertToDatabaseValue($uid, $platform);
        $loaded = $type->convertToPHPValue($stored, $platform);

        $this->assertSame($this->expectedDatabaseValue($uid, $platform), $stored);
        $this->assertInstanceOf(DummyUuidV7::class, $loaded);
        $this->assertSame($uid->toRfc4122(), $loaded->toRfc4122());
    }

    #[DataProvider('providePlatforms')]
    public function testUuidTypeAcceptsUuidVersionsAndUlid(AbstractPlatform $platform)
    {
        $type = new UuidType();

        foreach ([new UuidV4(), new UuidV7(), new Ulid()] as $uid) {
            $stored = $type->convertToDatabaseValue($uid, $platform);
            $loaded = $type->convertToPHPValue($stored, $platform);

            $this->assertSame($this->expectedDatabaseValue($uid, $platform), $stored);
            $this->assertInstanceOf(Uuid::class, $loaded);
            $this->assertSame($uid->toRfc4122(), $loaded->toRfc4122());
        }
    }

    #[DataProvider('providePlatforms')]
    public function testUlidTypeAcceptsUlidAndUuid(AbstractPlatform $platform)
    {
        $type = new UlidType();

        foreach ([new Ulid(), new UuidV4(), new UuidV7()] as $uid) {
            $stored = $type->convertToDatabaseValue($uid, $platform);
            $loaded = $type->convertToPHPValue($stored, $platform);

            $this->assertSame($this->expectedDatabaseValue($uid, $platform), $stored);
            $this->assertInstanceOf(Ulid::class, $loaded);
            $this->assertSame($uid->toRfc4122(), $loaded->toRfc4122());
        }
    }

    public static function providePlatforms(): \Generator
    {
        yield [new PostgreSQLPlatform()];
        yield [new MySQLPlatform()];
        yield [new MariaDBPlatform()];
        yield [self::getSqlitePlatform()];
    }

    private function createUserIdType(): AbstractUidType
    {
        return new class extends AbstractUidType {
            public function getName(): string
            {
                return 'user_id';
            }

            protected function getUidClass(): string
            {
                return DummyUuidV7::class;
            }
        };
    }

    private function expectedDatabaseValue(AbstractUid $uid, AbstractPlatform $platform): string
    {
        return $platform instanceof PostgreSQLPlatform ? $uid->toRfc4122() : $uid->toBinary();
    }

    private static function getSqlitePlatform(): AbstractPlatform
    {
        if (interface_exists(Exception::class)) {
            // DBAL 4+
            return new SQLitePlatform();
        }

        return new \Doctrine\DBAL\Platforms\SqlitePlatform();
    }
}

class DummyUuidV7 extends UuidV7
{
}

// @php-cs-fixer-ignore fully_qualified_strict_types
