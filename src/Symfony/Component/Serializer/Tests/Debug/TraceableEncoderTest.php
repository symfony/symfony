<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Debug;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\DataCollector\SerializerDataCollector;
use Symfony\Component\Serializer\Debug\TraceableEncoder;
use Symfony\Component\Serializer\Debug\TraceableSerializer;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\EncoderInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

class TraceableEncoderTest extends TestCase
{
    public function testForwardsToEncoder()
    {
        $encoder = $this->createMock(EncoderInterface::class);
        $encoder
            ->expects($this->once())
            ->method('encode')
            ->with('data', 'format', $this->isArray())
            ->willReturn('encoded');

        $decoder = $this->createMock(DecoderInterface::class);
        $decoder
            ->expects($this->once())
            ->method('decode')
            ->with('data', 'format', $this->isArray())
            ->willReturn('decoded');

        $this->assertSame('encoded', (new TraceableEncoder($encoder, new SerializerDataCollector(), 'default'))->encode('data', 'format'));
        $this->assertSame('decoded', (new TraceableEncoder($decoder, new SerializerDataCollector(), 'default'))->decode('data', 'format'));
    }

    public function testCollectEncodingData()
    {
        $serializerName = uniqid('name', true);

        $encoder = $this->createStub(EncoderInterface::class);
        $decoder = $this->createStub(DecoderInterface::class);

        $dataCollector = $this->createMock(SerializerDataCollector::class);
        $dataCollector
            ->expects($this->once())
            ->method('collectEncoding')
            ->with($this->isString(), $encoder::class, $this->isFloat(), $serializerName);
        $dataCollector
            ->expects($this->once())
            ->method('collectDecoding')
            ->with($this->isString(), $decoder::class, $this->isFloat(), $serializerName);

        (new TraceableEncoder($encoder, $dataCollector, $serializerName))->encode('data', 'format', [TraceableSerializer::DEBUG_TRACE_ID => 'debug']);
        (new TraceableEncoder($decoder, $dataCollector, $serializerName))->decode('data', 'format', [TraceableSerializer::DEBUG_TRACE_ID => 'debug']);
    }

    public function testNotCollectEncodingDataIfNoDebugTraceId()
    {
        $encoder = $this->createStub(EncoderInterface::class);
        $decoder = $this->createStub(DecoderInterface::class);

        $dataCollector = $this->createMock(SerializerDataCollector::class);
        $dataCollector->expects($this->never())->method('collectEncoding');
        $dataCollector->expects($this->never())->method('collectDecoding');

        (new TraceableEncoder($encoder, $dataCollector, 'default'))->encode('data', 'format');
        (new TraceableEncoder($decoder, $dataCollector, 'default'))->decode('data', 'format');
    }

    public function testCannotEncodeIfNotEncoder()
    {
        $this->expectException(\BadMethodCallException::class);

        (new TraceableEncoder($this->createStub(DecoderInterface::class), new SerializerDataCollector(), 'default'))->encode('data', 'format');
    }

    public function testCannotDecodeIfNotDecoder()
    {
        $this->expectException(\BadMethodCallException::class);

        (new TraceableEncoder($this->createStub(EncoderInterface::class), new SerializerDataCollector(), 'default'))->decode('data', 'format');
    }

    public function testForwardsAwareInterfaces()
    {
        $encoder = new class implements EncoderInterface, SerializerAwareInterface, NormalizerAwareInterface, DenormalizerAwareInterface {
            public ?SerializerInterface $serializer = null;
            public ?NormalizerInterface $normalizer = null;
            public ?DenormalizerInterface $denormalizer = null;

            public function encode(mixed $data, string $format, array $context = []): string
            {
                return '';
            }

            public function supportsEncoding(string $format, array $context = []): bool
            {
                return true;
            }

            public function setSerializer(SerializerInterface $serializer): void
            {
                $this->serializer = $serializer;
            }

            public function setNormalizer(NormalizerInterface $normalizer): void
            {
                $this->normalizer = $normalizer;
            }

            public function setDenormalizer(DenormalizerInterface $denormalizer): void
            {
                $this->denormalizer = $denormalizer;
            }
        };

        $serializer = $this->createStub(SerializerInterface::class);
        $normalizer = $this->createStub(NormalizerInterface::class);
        $denormalizer = $this->createStub(DenormalizerInterface::class);

        $traceableEncoder = new TraceableEncoder($encoder, new SerializerDataCollector());
        $traceableEncoder->setSerializer($serializer);
        $traceableEncoder->setNormalizer($normalizer);
        $traceableEncoder->setDenormalizer($denormalizer);

        $this->assertSame($serializer, $encoder->serializer);
        $this->assertSame($normalizer, $encoder->normalizer);
        $this->assertSame($denormalizer, $encoder->denormalizer);
    }

    public function testForwardsSerializerAwareToDualAwareEncoderInSerializer()
    {
        $encoder = new class implements EncoderInterface, SerializerAwareInterface, NormalizerAwareInterface {
            public ?SerializerInterface $serializer = null;
            public ?NormalizerInterface $normalizer = null;

            public function encode(mixed $data, string $format, array $context = []): string
            {
                return '';
            }

            public function supportsEncoding(string $format, array $context = []): bool
            {
                return true;
            }

            public function setSerializer(SerializerInterface $serializer): void
            {
                $this->serializer = $serializer;
            }

            public function setNormalizer(NormalizerInterface $normalizer): void
            {
                $this->normalizer = $normalizer;
            }
        };

        $serializer = new Serializer([], [$encoder]);

        $this->assertSame($serializer, $encoder->serializer);
        $this->assertNotNull($encoder->normalizer);
    }

    public function testForwardsSerializerAwareToLegacyEncoderInSerializer()
    {
        $encoder = new class implements EncoderInterface, SerializerAwareInterface {
            public ?SerializerInterface $serializer = null;

            public function encode(mixed $data, string $format, array $context = []): string
            {
                return '';
            }

            public function supportsEncoding(string $format, array $context = []): bool
            {
                return true;
            }

            public function setSerializer(SerializerInterface $serializer): void
            {
                $this->serializer = $serializer;
            }
        };

        $serializer = new Serializer([], [new TraceableEncoder($encoder, new SerializerDataCollector())]);

        $this->assertSame($serializer, $encoder->serializer);
    }

    public function testAwareSettersIgnoreEncodersWithoutAwareness()
    {
        $traceableEncoder = new TraceableEncoder($this->createStub(EncoderInterface::class), new SerializerDataCollector());

        $traceableEncoder->setSerializer($this->createStub(SerializerInterface::class));
        $traceableEncoder->setNormalizer($this->createStub(NormalizerInterface::class));
        $traceableEncoder->setDenormalizer($this->createStub(DenormalizerInterface::class));

        $this->assertSame('', $traceableEncoder->encode('data', 'format'));
    }

    public function testSupports()
    {
        $encoder = $this->createStub(EncoderInterface::class);
        $encoder->method('supportsEncoding')->willReturn(true);

        $decoder = $this->createStub(DecoderInterface::class);
        $decoder->method('supportsDecoding')->willReturn(true);

        $traceableEncoder = new TraceableEncoder($encoder, new SerializerDataCollector(), 'default');
        $traceableDecoder = new TraceableEncoder($decoder, new SerializerDataCollector(), 'default');

        $this->assertTrue($traceableEncoder->supportsEncoding('data'));
        $this->assertTrue($traceableDecoder->supportsDecoding('data'));
        $this->assertFalse($traceableEncoder->supportsDecoding('data'));
        $this->assertFalse($traceableDecoder->supportsEncoding('data'));
    }
}
