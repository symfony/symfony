<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\ChainNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

class ChainNormalizerTest extends TestCase
{
    public function testGetSupportedTypes()
    {
        $chain = new ChainNormalizer();

        $this->assertSame(['*' => false], $chain->getSupportedTypes('json'));
        $this->assertSame(['*' => false], $chain->getSupportedTypes(null));
    }

    public function testNormalizeUsesFirstSupportingNormalizer()
    {
        $first = $this->createMock(NormalizerInterface::class);
        $first->method('getSupportedTypes')->willReturn(['*' => false]);
        $first->expects($this->exactly(2))->method('supportsNormalization')->willReturn(false);
        $first->expects($this->never())->method('normalize');

        $second = $this->createMock(NormalizerInterface::class);
        $second->method('getSupportedTypes')->willReturn(['*' => false]);
        $second->expects($this->exactly(2))->method('supportsNormalization')->willReturn(true);
        $second->expects($this->once())->method('normalize')->with('data', 'json', [])->willReturn('normalized');

        $chain = new ChainNormalizer([$first, $second]);

        $this->assertSame('normalized', $chain->normalize('data', 'json'));
        $this->assertTrue($chain->supportsNormalization('data', 'json'));
    }

    public function testNestedChainGivesChildrenAccessToOuterNormalizer()
    {
        $childNormalizer = new class implements NormalizerInterface {
            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
            {
                return 'child';
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return isset($data->isChild);
            }
        };

        $leaf = new class implements NormalizerInterface, NormalizerAwareInterface, SerializerAwareInterface {
            public ?NormalizerInterface $normalizer = null;
            public ?SerializerInterface $serializer = null;

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function setNormalizer(NormalizerInterface $normalizer): void
            {
                $this->normalizer = $normalizer;
            }

            public function setSerializer(SerializerInterface $serializer): void
            {
                $this->serializer = $serializer;
            }

            public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
            {
                return ['child' => $this->normalizer->normalize($data->child, $format, $context)];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return isset($data->isParent);
            }
        };

        $inner = new ChainNormalizer([$leaf]);
        $outer = new ChainNormalizer([$childNormalizer, $inner]);

        $serializer = $this->createStub(SerializerInterface::class);
        $outer->setSerializer($serializer);

        $this->assertSame($outer, $leaf->normalizer);
        $this->assertSame($serializer, $leaf->serializer);
        $this->assertSame(['child' => 'child'], $outer->normalize((object) ['isParent' => true, 'child' => (object) ['isChild' => true]]));
    }

    public function testNormalizeScalarsAndArrays()
    {
        $chain = new ChainNormalizer([], [Serializer::EMPTY_ARRAY_AS_OBJECT => true]);

        $this->assertNull($chain->normalize(null));
        $this->assertSame('foo', $chain->normalize('foo'));
        $this->assertSame(['foo', 1], $chain->normalize(['foo', 1]));
        $this->assertEquals(new \ArrayObject(), $chain->normalize([]));
    }

    public function testChainCanBeNestedInSerializer()
    {
        $chain = new ChainNormalizer([new ObjectNormalizer()]);
        $serializer = new Serializer([$chain], ['json' => new JsonEncoder()]);

        $this->assertSame('{"foo":"bar"}', $serializer->serialize((object) ['foo' => 'bar'], 'json'));
    }

    public function testSerializerNestedObjectWithoutNormalizers()
    {
        $serializer = new Serializer();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('You must register at least one normalizer to be able to normalize objects.');

        $serializer->normalize(['nested' => new \stdClass()]);
    }

    public function testNormalizeUnsupportedObject()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('Could not normalize object of type "stdClass", no supporting normalizer found.');

        (new ChainNormalizer())->normalize(new \stdClass());
    }
}
