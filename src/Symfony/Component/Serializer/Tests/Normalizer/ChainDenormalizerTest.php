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
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\ChainDenormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

class ChainDenormalizerTest extends TestCase
{
    public function testGetSupportedTypes()
    {
        $chain = new ChainDenormalizer();

        $this->assertSame(['*' => false], $chain->getSupportedTypes('json'));
        $this->assertSame(['*' => false], $chain->getSupportedTypes(null));
    }

    public function testDenormalizeUsesFirstSupportingDenormalizer()
    {
        $first = $this->createMock(DenormalizerInterface::class);
        $first->method('getSupportedTypes')->willReturn(['*' => false]);
        $first->expects($this->exactly(2))->method('supportsDenormalization')->willReturn(false);
        $first->expects($this->never())->method('denormalize');

        $second = $this->createMock(DenormalizerInterface::class);
        $second->method('getSupportedTypes')->willReturn(['*' => false]);
        $second->expects($this->exactly(2))->method('supportsDenormalization')->willReturn(true);
        $second->expects($this->once())->method('denormalize')->with('data', 'Foo', 'json', [])->willReturn('denormalized');

        $chain = new ChainDenormalizer([$first, $second]);

        $this->assertSame('denormalized', $chain->denormalize('data', 'Foo', 'json'));
        $this->assertTrue($chain->supportsDenormalization('data', 'Foo', 'json'));
    }

    public function testScalarDenormalizerTakesPrecedenceOverScalarFallback()
    {
        $denormalizer = $this->createMock(DenormalizerInterface::class);
        $denormalizer->method('getSupportedTypes')->willReturn(['string' => true]);
        $denormalizer->expects($this->once())->method('supportsDenormalization')->willReturn(true);
        $denormalizer->expects($this->once())->method('denormalize')->with('foo', 'string', 'json', [])->willReturn('FOO');

        $chain = new ChainDenormalizer([$denormalizer]);

        $this->assertSame('FOO', $chain->denormalize('foo', 'string', 'json'));
    }

    public function testScalarFallback()
    {
        $chain = new ChainDenormalizer();

        $this->assertSame(42, $chain->denormalize(42, 'int'));
        $this->expectException(NotNormalizableValueException::class);
        $chain->denormalize('42', 'int');
    }

    public function testNestedChainGivesChildrenAccessToOuterDenormalizer()
    {
        $childDenormalizer = new class implements DenormalizerInterface {
            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return ['child'];
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return 'Child' === $type;
            }
        };

        $leaf = new class implements DenormalizerInterface, DenormalizerAwareInterface, SerializerAwareInterface {
            public ?DenormalizerInterface $denormalizer = null;
            public ?SerializerInterface $serializer = null;

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }

            public function setDenormalizer(DenormalizerInterface $denormalizer): void
            {
                $this->denormalizer = $denormalizer;
            }

            public function setSerializer(SerializerInterface $serializer): void
            {
                $this->serializer = $serializer;
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                return ['child' => $this->denormalizer->denormalize($data['child'], 'Child', $format, $context)];
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return isset($data['isParent']);
            }
        };

        $inner = new ChainDenormalizer([$leaf]);
        $outer = new ChainDenormalizer([$childDenormalizer, $inner]);
        $serializer = $this->createStub(SerializerInterface::class);
        $outer->setSerializer($serializer);

        $this->assertSame($outer, $leaf->denormalizer);
        $this->assertSame($serializer, $leaf->serializer);
        $this->assertSame(['child' => ['child']], $outer->denormalize(['isParent' => true, 'child' => 'value'], 'Parent'));
    }

    public function testDenormalizeRejectsPreexistingErrorContext()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Passing a value for "not_normalizable_value_exceptions" context key is not allowed.');

        (new ChainDenormalizer())->denormalize([], 'Foo', null, [
            DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            'not_normalizable_value_exceptions' => [],
        ]);
    }
}
