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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\Cache\Marshaller\SigningMarshaller;

class SigningMarshallerTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSignedValues(bool $useIgbinarySerialize)
    {
        if ($useIgbinarySerialize && (!\extension_loaded('igbinary') || version_compare('3.1.6', phpversion('igbinary'), '>'))) {
            $this->markTestSkipped('igbinary v3.1.6 or higher is required.');
        }

        $signingKey = str_repeat('k', 32);
        $marshaller = new SigningMarshaller($signingKey, new DefaultMarshaller($useIgbinarySerialize));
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
    #[TestWith(['null'])]
    #[TestWith(['false'])]
    public function testSignedValuesRejectInvalidValues(string $type)
    {
        $signingKey = str_repeat('k', 32);
        $payload = serialize(new SigningMarshallerWakeup());
        $value = match ($type) {
            'unsigned' => $payload,
            'wrong signing key' => self::sign($payload, 'a', str_repeat('x', 32)),
            'other key' => self::sign($payload, 'b', $signingKey),
            'no key', 'tampered' => self::sign($payload, 'a', $signingKey),
            'truncated' => substr(self::sign('N;', 'a', $signingKey), 0, 31),
            'null' => 'N;',
            'false' => 'b:0;',
        };
        if ('tampered' === $type) {
            $value[-1] = ~$value[-1];
        }
        $marshaller = new SigningMarshaller($signingKey, new DefaultMarshaller(false));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Failed to verify the signature of the value.');
        'no key' === $type ? $marshaller->unmarshall($value) : $marshaller->unmarshall($value, 'a');
    }

    public function testSignaturesAreBoundToNumericKeys()
    {
        $marshaller = new SigningMarshaller(str_repeat('k', 32));
        $serialized = $marshaller->marshall(['123' => 'value'], $failed);

        $this->assertSame('value', $marshaller->unmarshall($serialized[123], '123'));
        $this->assertSame('value', $marshaller->unmarshall($serialized[123], 123));
    }

    public function testFailedValuesAreNotSigned()
    {
        $marshaller = new SigningMarshaller(str_repeat('k', 32), new DefaultMarshaller(false));

        $this->assertSame([], $marshaller->marshall(['a' => static fn () => null], $failed));
        $this->assertSame(['a'], $failed);
    }

    public function testKeyIsPassedToTheDecoratedMarshaller()
    {
        $inner = new SigningMarshallerSpy();
        $marshaller = new SigningMarshaller(str_repeat('k', 32), $inner);

        $this->assertSame('value', $marshaller->unmarshall($marshaller->marshall(['a' => 'value'], $failed)['a'], 'a'));
        $this->assertSame(['a'], $inner->keys);
    }

    public function testEmptyValueIsPassedToTheDecoratedMarshaller()
    {
        $inner = new SigningMarshallerSpy();
        $marshaller = new SigningMarshaller(str_repeat('k', 32), $inner);

        $this->assertSame('', $marshaller->unmarshall('', 'a'));
        $this->assertSame(['a'], $inner->keys);
    }

    public function testSigningKeysRotate()
    {
        $newKey = str_repeat('n', 32);
        $oldKey = str_repeat('o', 32);
        $marshaller = new SigningMarshaller([$newKey, $oldKey], new DefaultMarshaller(false));

        $this->assertSame(self::sign(serialize(123), 'a', $newKey), $marshaller->marshall(['a' => 123], $failed)['a']);
        $this->assertSame(456, $marshaller->unmarshall(self::sign(serialize(456), 'a', $oldKey), 'a'));

        $this->expectException(\DomainException::class);
        $marshaller->unmarshall(self::sign(serialize(789), 'a', str_repeat('x', 32)), 'a');
    }

    public function testNullKeyAcceptsUnsignedValues()
    {
        $signingKey = str_repeat('k', 32);
        $marshaller = new SigningMarshaller([$signingKey, null], new DefaultMarshaller(false));

        $this->assertSame(self::sign(serialize(123), 'a', $signingKey), $marshaller->marshall(['a' => 123], $failed)['a']);
        $this->assertSame(123, $marshaller->unmarshall(self::sign(serialize(123), 'a', $signingKey), 'a'));
        $this->assertSame(456, $marshaller->unmarshall(serialize(456), 'a'));
        $this->assertFalse($marshaller->unmarshall('b:0;', 'a'));
    }

    public function testFirstNullKeyDoesNotSign()
    {
        $signingKey = str_repeat('k', 32);
        $marshaller = new SigningMarshaller(static fn () => [null, $signingKey], new DefaultMarshaller(false));

        $this->assertSame(['a' => serialize(123)], $marshaller->marshall(['a' => 123], $failed));
        $this->assertSame(123, $marshaller->unmarshall(serialize(123), 'a'));
        $this->assertSame(456, $marshaller->unmarshall(self::sign(serialize(456), 'a', $signingKey), 'a'));
    }

    public function testSigningKeyTooShort()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The signing key must be at least 32 bytes long.');
        new SigningMarshaller(str_repeat('k', 31));
    }

    #[TestWith([[]])]
    #[TestWith([['01234567890123456789012345678901', 'short']])]
    #[TestWith([[null, 'short']])]
    public function testInvalidListOfSigningKeys(array $signingKeys)
    {
        $this->expectException(InvalidArgumentException::class);
        new SigningMarshaller($signingKeys);
    }

    public function testSigningKeyClosureIsCalledOnFirstUse()
    {
        $calls = 0;
        $marshaller = new SigningMarshaller(static function () use (&$calls) {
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
        $marshaller = new SigningMarshaller(static fn () => [str_repeat('n', 32), $oldKey], new DefaultMarshaller(false));

        $this->assertSame(123, $marshaller->unmarshall(self::sign(serialize(123), 'a', $oldKey), 'a'));
    }

    public function testSigningKeyClosureCanDisableSigning()
    {
        $marshaller = new SigningMarshaller(static fn () => null, new DefaultMarshaller(false));

        $this->assertSame(['a' => serialize(123)], $marshaller->marshall(['a' => 123], $failed));
        $this->assertSame(123, $marshaller->unmarshall(serialize(123), 'a'));
    }

    public function testSigningKeyClosureTooShort()
    {
        $marshaller = new SigningMarshaller(static fn () => str_repeat('k', 31));

        $this->expectException(InvalidArgumentException::class);
        $marshaller->marshall(['a' => 123], $failed);
    }

    private static function sign(string $payload, string $key, string $signingKey): string
    {
        return $payload.hash_hmac('sha256', pack('N', \strlen($key)).$key.$payload, $signingKey, true);
    }
}

class SigningMarshallerWakeup
{
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Unverified data must not be decoded.');
    }
}

class SigningMarshallerSpy implements MarshallerInterface
{
    public array $keys = [];

    public function marshall(array $values, ?array &$failed): array
    {
        $failed = [];

        return $values;
    }

    public function unmarshall(string $value/* , ?string $key = null */): mixed
    {
        $this->keys[] = 1 < \func_num_args() ? func_get_arg(1) : null;

        return $value;
    }
}
