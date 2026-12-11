<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Marshaller;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;

class DefaultMarshallerTest extends TestCase
{
    public function testSerialize()
    {
        $marshaller = new DefaultMarshaller();
        $values = [
            'a' => 123,
            'b' => static function () {},
        ];

        $expected = ['a' => serialize(123)];
        $this->assertSame($expected, $marshaller->marshall($values, $failed));
        $this->assertSame(['b'], $failed);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSignedValues(bool $useIgbinarySerialize)
    {
        if ($useIgbinarySerialize && (!\extension_loaded('igbinary') || version_compare('3.1.6', phpversion('igbinary'), '>'))) {
            $this->markTestSkipped('igbinary v3.1.6 or higher is required.');
        }

        $signingKey = str_repeat('k', 32);
        $marshaller = new DefaultMarshaller($useIgbinarySerialize, false, $signingKey);
        $serialized = $marshaller->marshall(['a' => ['foo' => 'bar'], 'b' => false, 'c' => null], $failed);
        $payload = $useIgbinarySerialize ? igbinary_serialize(['foo' => 'bar']) : serialize(['foo' => 'bar']);

        $this->assertSame([], $failed);
        $this->assertSame(self::sign($payload, 'a', $signingKey), $serialized['a']);
        $this->assertSame(['foo' => 'bar'], $marshaller->unmarshall($serialized['a'], 'a'));
        $this->assertFalse($marshaller->unmarshall($serialized['b'], 'b'));
        $this->assertNull($marshaller->unmarshall($serialized['c'], 'c'));
    }

    #[TestWith(['unsigned'])]
    #[TestWith(['wrong signing key'])]
    #[TestWith(['other key'])]
    #[TestWith(['no key'])]
    #[TestWith(['tampered'])]
    #[TestWith(['truncated'])]
    #[TestWith(['empty'])]
    #[TestWith(['null'])]
    #[TestWith(['false'])]
    public function testSignedValuesRejectInvalidValues(string $type)
    {
        $signingKey = str_repeat('k', 32);
        $payload = serialize(new DefaultMarshallerWakeup());
        $value = match ($type) {
            'unsigned' => $payload,
            'wrong signing key' => self::sign($payload, 'a', str_repeat('x', 32)),
            'other key' => self::sign($payload, 'b', $signingKey),
            'no key', 'tampered' => self::sign($payload, 'a', $signingKey),
            'truncated' => substr(self::sign('N;', 'a', $signingKey), 0, 31),
            'empty' => '',
            'null' => 'N;',
            'false' => 'b:0;',
        };
        if ('tampered' === $type) {
            $value[-1] = ~$value[-1];
        }
        $marshaller = new DefaultMarshaller(false, false, $signingKey);

        $this->expectException(\DomainException::class);
        'no key' === $type ? $marshaller->unmarshall($value) : $marshaller->unmarshall($value, 'a');
    }

    public function testSignaturesAreBoundToNumericKeys()
    {
        $marshaller = new DefaultMarshaller(false, false, str_repeat('k', 32));
        $serialized = $marshaller->marshall(['123' => 'value'], $failed);

        $this->assertSame('value', $marshaller->unmarshall($serialized[123], '123'));
        $this->assertSame('value', $marshaller->unmarshall($serialized[123], 123));
    }

    public function testSigningKeysRotate()
    {
        $newKey = str_repeat('n', 32);
        $oldKey = str_repeat('o', 32);
        $marshaller = new DefaultMarshaller(false, false, [$newKey, $oldKey]);

        $this->assertSame(self::sign(serialize(123), 'a', $newKey), $marshaller->marshall(['a' => 123], $failed)['a']);
        $this->assertSame(456, $marshaller->unmarshall(self::sign(serialize(456), 'a', $oldKey), 'a'));

        $this->expectException(\DomainException::class);
        $marshaller->unmarshall(self::sign(serialize(789), 'a', str_repeat('x', 32)), 'a');
    }

    public function testNullKeyAcceptsUnsignedValues()
    {
        $signingKey = str_repeat('k', 32);
        $marshaller = new DefaultMarshaller(false, false, [$signingKey, null]);

        $this->assertSame(self::sign(serialize(123), 'a', $signingKey), $marshaller->marshall(['a' => 123], $failed)['a']);
        $this->assertSame(123, $marshaller->unmarshall(self::sign(serialize(123), 'a', $signingKey), 'a'));
        $this->assertSame(456, $marshaller->unmarshall(serialize(456), 'a'));
        $this->assertFalse($marshaller->unmarshall('b:0;', 'a'));
    }

    public function testFirstNullKeyDoesNotSign()
    {
        $signingKey = str_repeat('k', 32);
        $marshaller = new DefaultMarshaller(false, false, static fn () => [null, $signingKey]);

        $this->assertSame(['a' => serialize(123)], $marshaller->marshall(['a' => 123], $failed));
        $this->assertSame(123, $marshaller->unmarshall(serialize(123), 'a'));
        $this->assertSame(456, $marshaller->unmarshall(self::sign(serialize(456), 'a', $signingKey), 'a'));
    }

    public function testSigningKeyTooShort()
    {
        $this->expectException(InvalidArgumentException::class);
        new DefaultMarshaller(null, false, str_repeat('k', 31));
    }

    #[TestWith([[]])]
    #[TestWith([['01234567890123456789012345678901', 'short']])]
    #[TestWith([[null, 'short']])]
    public function testInvalidListOfSigningKeys(array $signingKeys)
    {
        $this->expectException(InvalidArgumentException::class);
        new DefaultMarshaller(null, false, $signingKeys);
    }

    public function testSigningKeyClosureIsCalledOnFirstUse()
    {
        $calls = 0;
        $marshaller = new DefaultMarshaller(null, false, static function () use (&$calls) {
            ++$calls;

            return str_repeat('k', 32);
        });
        $this->assertSame(0, $calls);

        $serialized = $marshaller->marshall(['a' => 123, 'b' => 456], $failed);
        $this->assertSame(123, $marshaller->unmarshall($serialized['a'], 'a'));
        $this->assertSame(1, $calls);
    }

    public function testSigningKeyClosureCanReturnAList()
    {
        $oldKey = str_repeat('o', 32);
        $marshaller = new DefaultMarshaller(null, false, static fn () => [str_repeat('n', 32), $oldKey]);

        $this->assertSame(123, $marshaller->unmarshall(self::sign(serialize(123), 'a', $oldKey), 'a'));
    }

    public function testSigningKeyClosureCanDisableSigning()
    {
        $marshaller = new DefaultMarshaller(false, false, static fn () => null);

        $this->assertSame(['a' => serialize(123)], $marshaller->marshall(['a' => 123], $failed));
        $this->assertSame(123, $marshaller->unmarshall(serialize(123), 'a'));
    }

    public function testSigningKeyClosureTooShort()
    {
        $marshaller = new DefaultMarshaller(null, false, static fn () => str_repeat('k', 31));

        $this->expectException(InvalidArgumentException::class);
        $marshaller->marshall(['a' => 123], $failed);
    }

    #[RequiresPhpExtension('igbinary')]
    public function testIgbinarySerialize()
    {
        if (version_compare('3.1.6', phpversion('igbinary'), '>')) {
            $this->markTestSkipped('igbinary needs to be v3.1.6 or higher.');
        }

        $marshaller = new DefaultMarshaller(true);
        $values = [
            'a' => 123,
            'b' => static function () {},
        ];

        $expected = ['a' => igbinary_serialize(123)];
        $this->assertSame($expected, $marshaller->marshall($values, $failed));
        $this->assertSame(['b'], $failed);
    }

    public function testNativeUnserialize()
    {
        $marshaller = new DefaultMarshaller();
        $this->assertNull($marshaller->unmarshall(serialize(null)));
        $this->assertFalse($marshaller->unmarshall(serialize(false)));
        $this->assertSame('', $marshaller->unmarshall(serialize('')));
        $this->assertSame(0, $marshaller->unmarshall(serialize(0)));
    }

    #[RequiresPhpExtension('igbinary')]
    public function testIgbinaryUnserialize()
    {
        if (version_compare('3.1.6', phpversion('igbinary'), '>')) {
            $this->markTestSkipped('igbinary needs to be v3.1.6 or higher.');
        }

        $marshaller = new DefaultMarshaller();
        $this->assertNull($marshaller->unmarshall(igbinary_serialize(null)));
        $this->assertFalse($marshaller->unmarshall(igbinary_serialize(false)));
        $this->assertSame('', $marshaller->unmarshall(igbinary_serialize('')));
        $this->assertSame(0, $marshaller->unmarshall(igbinary_serialize(0)));
    }

    public function testNativeUnserializeNotFoundClass()
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Class not found: NotExistingClass');
        (new DefaultMarshaller())->unmarshall('O:16:"NotExistingClass":0:{}');
    }

    #[RequiresPhpExtension('igbinary')]
    public function testIgbinaryUnserializeNotFoundClass()
    {
        if (version_compare('3.1.6', phpversion('igbinary'), '>')) {
            $this->markTestSkipped('igbinary needs to be v3.1.6 or higher.');
        }

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Class not found: NotExistingClass');
        $marshaller = new DefaultMarshaller();
        $marshaller->unmarshall(rawurldecode('%00%00%00%02%17%10NotExistingClass%14%00'));
    }

    public function testNativeUnserializeInvalid()
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('unserialize(): Error at offset 0 of 3 bytes');
        $marshaller = new DefaultMarshaller();
        set_error_handler(static fn () => false);
        try {
            @$marshaller->unmarshall(':::');
        } finally {
            restore_error_handler();
        }
    }

    #[RequiresPhpExtension('igbinary')]
    public function testIgbinaryUnserializeInvalid()
    {
        if (version_compare('3.1.6', phpversion('igbinary'), '>')) {
            $this->markTestSkipped('igbinary needs to be v3.1.6 or higher.');
        }

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('igbinary_unserialize_zval: unknown type \'61\', position 5');
        $marshaller = new DefaultMarshaller();
        set_error_handler(static fn () => false);
        try {
            @$marshaller->unmarshall(rawurldecode('%00%00%00%02abc'));
        } finally {
            restore_error_handler();
        }
    }

    public function testSerializeDebug()
    {
        $marshaller = new DefaultMarshaller(false, true);
        $values = [
            'a' => static function () {},
        ];

        $this->expectException(\ValueError::class);
        $marshaller->marshall($values, $failed);
    }

    private static function sign(string $payload, string $key, string $signingKey): string
    {
        return $payload.hash_hmac('sha256', pack('N', \strlen($key)).$key.$payload, $signingKey, true);
    }
}

class DefaultMarshallerWakeup
{
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Unverified data must not be decoded.');
    }
}
