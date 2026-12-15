<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Uid\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Exception\InvalidArgumentException;
use Symfony\Component\Uid\MaxUlid;
use Symfony\Component\Uid\NilUlid;
use Symfony\Component\Uid\Tests\Fixtures\CustomUlid;
use Symfony\Component\Uid\TimeOrderedUidInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV4;

class UlidTest extends TestCase
{
    #[Group('time-sensitive')]
    public function testGenerate()
    {
        $a = new Ulid();
        $b = new Ulid();
        usleep(-10000);
        $c = new Ulid();

        $this->assertSame(0, strncmp($a, $b, 20));
        $this->assertSame(0, strncmp($a, $c, 20));
        $a = base_convert(strtr(substr($a, -6), 'ABCDEFGHJKMNPQRSTVWXYZ', 'abcdefghijklmnopqrstuv'), 32, 10);
        $b = base_convert(strtr(substr($b, -6), 'ABCDEFGHJKMNPQRSTVWXYZ', 'abcdefghijklmnopqrstuv'), 32, 10);
        $c = base_convert(strtr(substr($c, -6), 'ABCDEFGHJKMNPQRSTVWXYZ', 'abcdefghijklmnopqrstuv'), 32, 10);
        $this->assertSame(1, $b - $a);
        $this->assertSame(1, $c - $b);
    }

    #[RunInSeparateProcess]
    public function testGenerateWithTimestampOverflow()
    {
        $time = \DateTimeImmutable::createFromFormat('U.u', '281474976710.655000');
        $uid = Ulid::generate($time);

        $this->assertTrue(Ulid::isValid($uid));
        $this->assertSame('281474976710655', Ulid::fromString($uid)->getDateTime()->format('Uv'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The timestamp must fit in 48 bits.');

        Ulid::generate(\DateTimeImmutable::createFromFormat('U.u', '281474976710.656000'));
    }

    public function testWithInvalidUlid()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid ULID.');

        new Ulid('this is not a ulid');
    }

    public function testInvalidUlidContainsInvalidValue()
    {
        $invalidUlid = 'this is not a ulid';

        try {
            new Ulid($invalidUlid);
            $this->fail(\sprintf('Expected "%s" to be thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Invalid ULID.', $e->getMessage());
            $this->assertSame($invalidUlid, $e->invalidValue);
        }
    }

    public function testBinary()
    {
        $ulid = new Ulid('00000000000000000000000000');
        $this->assertSame("\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0", $ulid->toBinary());

        $ulid = new Ulid('3zzzzzzzzzzzzzzzzzzzzzzzzz');
        $this->assertSame('7fffffffffffffffffffffffffffffff', bin2hex($ulid->toBinary()));

        $this->assertTrue($ulid->equals(Ulid::fromString(hex2bin('7fffffffffffffffffffffffffffffff'))));
    }

    public function testBinaryAcrossWordBoundary()
    {
        $this->assertSame('80000000000000010000000000000000', bin2hex((new Ulid('4000000000000G000000000000'))->toBinary()));
        $this->assertSame('00000000000000008000000000000001', bin2hex((new Ulid('00000000000008000000000001'))->toBinary()));
    }

    public function toHex()
    {
        $ulid = Ulid::fromString('1BVXue8CnY8ogucrHX3TeF');
        $this->assertSame('0x0177058f4dacd0b2a990a49af02bc008', $ulid->toHex());
    }

    public function testFromUuid()
    {
        $uuid = new UuidV4();

        $ulid = Ulid::fromString($uuid);

        $this->assertSame($uuid->toBase32(), (string) $ulid);
        $this->assertSame($ulid->toBase32(), (string) $ulid);
        $this->assertSame((string) $uuid, $ulid->toRfc4122());
        $this->assertTrue($ulid->equals(Ulid::fromString($uuid)));
    }

    public function testBase58()
    {
        $ulid = new Ulid('00000000000000000000000000');
        $this->assertSame('1111111111111111111111', $ulid->toBase58());

        $ulid = Ulid::fromString("\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF");
        $this->assertSame('YcVfxkQb6JRzqk5kF2tNLv', $ulid->toBase58());
        $this->assertTrue($ulid->equals(Ulid::fromString('YcVfxkQb6JRzqk5kF2tNLv')));
    }

    #[Group('time-sensitive')]
    public function testGetDateTime()
    {
        $time = microtime(false);
        $ulid = new Ulid();
        $time = substr($time, 11).substr($time, 1, 4);

        $this->assertEquals(\DateTimeImmutable::createFromTimestamp((float) $time), $ulid->getDateTime());

        $this->assertEquals(\DateTimeImmutable::createFromTimestamp(0), (new Ulid('000000000079KA1307SR9X4MV3'))->getDateTime());
        $this->assertEquals(\DateTimeImmutable::createFromTimestamp(0.001), (new Ulid('000000000179KA1307SR9X4MV3'))->getDateTime());
        $this->assertEquals(\DateTimeImmutable::createFromFormat('U.u', '281474976710.654'), (new Ulid('7ZZZZZZZZY79KA1307SR9X4MV3'))->getDateTime());
        $this->assertEquals(\DateTimeImmutable::createFromFormat('U.u', '281474976710.655'), (new Ulid('7ZZZZZZZZZ79KA1307SR9X4MV3'))->getDateTime());
    }

    public function testLowercaseBase32AtTimestampBoundary()
    {
        $value = '7zzzzzzzzzabcdefghjkmnpqrs';

        $this->assertTrue(Ulid::isValid($value));
        $this->assertSame(strtoupper($value), (string) new Ulid($value));
    }

    #[TestWith(['80000000000000000000000000'])]
    #[TestWith(['01ARZ3NDEKTSV4RRFFQ69G5FAi'])]
    #[TestWith(['01ARZ3NDEKTSV4RRFFQ69G5FAl'])]
    #[TestWith(['01ARZ3NDEKTSV4RRFFQ69G5FAo'])]
    #[TestWith(['01ARZ3NDEKTSV4RRFFQ69G5FAu'])]
    public function testInvalidBase32(string $value)
    {
        $this->assertFalse(Ulid::isValid($value));

        $this->expectException(InvalidArgumentException::class);
        new Ulid($value);
    }

    public function testIsValid()
    {
        $this->assertFalse(Ulid::isValid('not a ulid'));
        $this->assertTrue(Ulid::isValid('00000000000000000000000000'));
        $this->assertTrue(Ulid::isValid('1BVXue8CnY8ogucrHX3TeF', Ulid::FORMAT_BASE_58));
        $this->assertFalse(Ulid::isValid('1BVXue8CnY8ogucrHX3TeF', Ulid::FORMAT_BASE_32));
        $this->assertFalse(Ulid::isValid('zzzzzzzzzzzzzzzzzzzzzz', Ulid::FORMAT_BASE_58));
        $this->assertTrue(Ulid::isValid('0177058f-4dac-d0b2-a990-a49af02bc008', Ulid::FORMAT_RFC_4122));
        $this->assertFalse(Ulid::isValid('0177058f-4dac-d0b2-a990-a49af02bc008', Ulid::FORMAT_BASE_32));
        $this->assertTrue(Ulid::isValid("\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08", Ulid::FORMAT_BINARY));
        $this->assertTrue(Ulid::isValid(new Ulid()->toString()));
        $this->assertTrue(Ulid::isValid(new Ulid()->toRfc4122(), Ulid::FORMAT_RFC_4122));
    }

    public function testIsValidWithVariousFormat()
    {
        $ulid = new Ulid();

        $this->assertTrue(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_BASE_32));
        $this->assertFalse(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_BASE_32));
        $this->assertFalse(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_BASE_32));
        $this->assertFalse(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_BASE_32));

        $this->assertFalse(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_BASE_58));
        $this->assertTrue(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_BASE_58));
        $this->assertFalse(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_BASE_58));
        $this->assertFalse(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_BASE_58));

        $this->assertFalse(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_BINARY));
        $this->assertFalse(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_BINARY));
        $this->assertTrue(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_BINARY));
        $this->assertFalse(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_BINARY));

        $this->assertFalse(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_RFC_4122));
        $this->assertFalse(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_RFC_4122));
        $this->assertFalse(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_RFC_4122));
        $this->assertTrue(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_RFC_4122));

        $this->assertFalse(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_RFC_9562));
        $this->assertFalse(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_RFC_9562));
        $this->assertFalse(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_RFC_9562));
        $this->assertTrue(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_RFC_9562));

        $this->assertTrue(Ulid::isValid($ulid->toBase32(), Ulid::FORMAT_ALL));
        $this->assertTrue(Ulid::isValid($ulid->toBase58(), Ulid::FORMAT_ALL));
        $this->assertTrue(Ulid::isValid($ulid->toBinary(), Ulid::FORMAT_ALL));
        $this->assertTrue(Ulid::isValid($ulid->toRfc4122(), Ulid::FORMAT_ALL));

        $this->assertFalse(Ulid::isValid('30J7CNpDMfXPZrCsn4Cgey', Ulid::FORMAT_BASE_58), 'Fake base-58 string with the "O" forbidden char is not valid');
    }

    public function testEquals()
    {
        $a = new Ulid();
        $b = new Ulid();

        $this->assertTrue($a->equals($a));
        $this->assertFalse($a->equals($b));
        $this->assertFalse($a->equals((string) $a));
    }

    #[Group('time-sensitive')]
    public function testCompare()
    {
        $a = new Ulid();
        $b = new Ulid();

        $this->assertSame(0, $a->compare($a));
        $this->assertLessThan(0, $a->compare($b));
        $this->assertGreaterThan(0, $b->compare($a));

        usleep(1001);
        $c = new Ulid();

        $this->assertLessThan(0, $b->compare($c));
        $this->assertGreaterThan(0, $c->compare($b));
    }

    public function testFromBinary()
    {
        $this->assertEquals(
            Ulid::fromString("\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08"),
            Ulid::fromBinary("\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08")
        );
    }

    #[DataProvider('provideInvalidBinaryFormat')]
    public function testFromBinaryInvalidFormat(string $ulid)
    {
        $this->expectException(InvalidArgumentException::class);

        Ulid::fromBinary($ulid);
    }

    public static function provideInvalidBinaryFormat(): array
    {
        return [
            ['01EW2RYKDCT2SAK454KBR2QG08'],
            ['1BVXue8CnY8ogucrHX3TeF'],
            ['0177058f-4dac-d0b2-a990-a49af02bc008'],
        ];
    }

    public function testInvalidBinaryUidContainsInvalidValue()
    {
        $invalidBinary = '01EW2RYKDCT2SAK454KBR2QG08';

        try {
            Ulid::fromBinary($invalidBinary);
            $this->fail(\sprintf('Expected "%s" to be thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Invalid binary uid provided.', $e->getMessage());
            $this->assertSame($invalidBinary, $e->invalidValue);
        }
    }

    public function testFromBase58()
    {
        $this->assertEquals(
            Ulid::fromString('1BVXue8CnY8ogucrHX3TeF'),
            Ulid::fromBase58('1BVXue8CnY8ogucrHX3TeF')
        );
    }

    #[DataProvider('provideInvalidBase58Format')]
    public function testFromBase58InvalidFormat(string $ulid)
    {
        $this->expectException(InvalidArgumentException::class);

        Ulid::fromBase58($ulid);
    }

    public static function provideInvalidBase58Format(): array
    {
        return [
            ["\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08"],
            ['01EW2RYKDCT2SAK454KBR2QG08'],
            ['0177058f-4dac-d0b2-a990-a49af02bc008'],
        ];
    }

    public function testFromBase32()
    {
        $this->assertEquals(
            Ulid::fromString('01EW2RYKDCT2SAK454KBR2QG08'),
            Ulid::fromBase32('01EW2RYKDCT2SAK454KBR2QG08')
        );
    }

    #[DataProvider('provideInvalidBase32Format')]
    public function testFromBase32InvalidFormat(string $ulid)
    {
        $this->expectException(InvalidArgumentException::class);

        Ulid::fromBase32($ulid);
    }

    public static function provideInvalidBase32Format(): array
    {
        return [
            ["\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08"],
            ['1BVXue8CnY8ogucrHX3TeF'],
            ['0177058f-4dac-d0b2-a990-a49af02bc008'],
        ];
    }

    public function testFromRfc4122()
    {
        $this->assertEquals(
            Ulid::fromString('0177058f-4dac-d0b2-a990-a49af02bc008'),
            Ulid::fromRfc4122('0177058f-4dac-d0b2-a990-a49af02bc008')
        );
    }

    #[DataProvider('provideInvalidRfc4122Format')]
    public function testFromRfc4122InvalidFormat(string $ulid)
    {
        $this->expectException(InvalidArgumentException::class);

        Ulid::fromRfc4122($ulid);
    }

    public static function provideInvalidRfc4122Format(): array
    {
        return [
            ["\x01\x77\x05\x8F\x4D\xAC\xD0\xB2\xA9\x90\xA4\x9A\xF0\x2B\xC0\x08"],
            ['01EW2RYKDCT2SAK454KBR2QG08'],
            ['1BVXue8CnY8ogucrHX3TeF'],
        ];
    }

    public function testFromStringOnExtendedClassReturnsStatic()
    {
        $this->assertInstanceOf(CustomUlid::class, CustomUlid::fromString((new CustomUlid())->toBinary()));
    }

    public function testFromStringBase58Padding()
    {
        $this->assertInstanceOf(Ulid::class, Ulid::fromString('111111111u9QRyVM94rdmZ'));
    }

    #[TestWith(['00000000-0000-0000-0000-000000000000'])]
    #[TestWith(['1111111111111111111111'])]
    #[TestWith(['00000000000000000000000000'])]
    public function testNilUlid(string $ulid)
    {
        $ulid = Ulid::fromString($ulid);

        $this->assertInstanceOf(NilUlid::class, $ulid);
        $this->assertSame('00000000000000000000000000', (string) $ulid);
    }

    public function testNewNilUlid()
    {
        $this->assertSame('00000000000000000000000000', (string) new NilUlid());
    }

    #[TestWith(['ffffffff-ffff-ffff-ffff-ffffffffffff'])]
    #[TestWith(['7zzzzzzzzzzzzzzzzzzzzzzzzz'])]
    public function testMaxUlid(string $ulid)
    {
        $ulid = Ulid::fromString($ulid);

        $this->assertInstanceOf(MaxUlid::class, $ulid);
        $this->assertSame('7ZZZZZZZZZZZZZZZZZZZZZZZZZ', (string) $ulid);
    }

    public function testNewMaxUlid()
    {
        $this->assertSame('7ZZZZZZZZZZZZZZZZZZZZZZZZZ', (string) new MaxUlid());
    }

    public function testToString()
    {
        $this->assertSame('01HK77WP8T7107EZH9CNAES202', (new Ulid('01HK77WP8T7107EZH9CNAES202'))->toString());
    }

    public function testCreateBoundaries()
    {
        $time = new \DateTimeImmutable('2026-04-13 09:30:00.123 UTC');
        [$min, $max] = Ulid::createBoundaries($time);

        $this->assertSame('01KP32TAHV0000000000000000', (string) $min);
        $this->assertSame('01KP32TAHVZZZZZZZZZZZZZZZZ', (string) $max);
        $this->assertSame($time->format('Uv'), $min->getDateTime()->format('Uv'));

        $inside = new Ulid(Ulid::generate($time));
        $this->assertLessThan(0, $min->compare($inside));
        $this->assertGreaterThan(0, $max->compare($inside));
    }

    public function testCreateBoundariesWithoutTime()
    {
        [$min, $max] = Ulid::createBoundaries();

        $this->assertSame(substr($min, 0, 10), substr($max, 0, 10));
        $this->assertEqualsWithDelta(time(), $min->getDateTime()->getTimestamp(), 1);
    }

    public function testCreateBoundariesOnExtendedClassReturnsStatic()
    {
        [$min, $max] = CustomUlid::createBoundaries();

        $this->assertInstanceOf(CustomUlid::class, $min);
        $this->assertInstanceOf(CustomUlid::class, $max);
    }

    public function testCreateBoundariesLeavesTheGeneratorClockAlone()
    {
        Ulid::createBoundaries(new \DateTimeImmutable('@4102444800'));

        $this->assertLessThan(new \DateTimeImmutable('+1 day'), new Ulid()->getDateTime());
    }

    public function testTimeOrderedUid()
    {
        $this->assertInstanceOf(TimeOrderedUidInterface::class, new Ulid());
    }
}
