<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\DiscriminatorMap;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class ExternalDiscriminatorTest extends TestCase
{
    #[TestWith([ExternalDiscriminatorRecord::class])]
    #[TestWith([ExternalDiscriminatorRecordWithConstructor::class])]
    public function testSelectsPayloadClassFromSiblingKey(string $recordClass)
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());
        $normalizer = new ObjectNormalizer($metadata, null, null, new ReflectionExtractor(), new ClassDiscriminatorFromClassMetadata($metadata));
        $serializer = new Serializer([$normalizer]);

        $record = $serializer->denormalize(['type' => 'text', 'payload' => ['message' => 'Hello']], $recordClass);

        $this->assertSame('text', $record->type);
        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
        $this->assertSame('Hello', $record->payload->message);

        $record = $serializer->denormalize(['payload' => ['url' => '/image.png'], 'type' => 'image'], $recordClass);

        $this->assertInstanceOf(ExternalImagePayload::class, $record->payload);
        $this->assertSame('/image.png', $record->payload->url);

        $record = $serializer->denormalize(['payload' => ['kind' => 'text', 'message' => 'Fallback']], ExternalDiscriminatorRecord::class);

        $this->assertInstanceOf(ExternalTextPayload::class, $record->payload);
    }
}

class ExternalDiscriminatorRecord
{
    public string $type;

    #[Context(denormalizationContext: [AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
    public ExternalPayload $payload;
}

class ExternalDiscriminatorRecordWithConstructor
{
    public function __construct(
        public string $type,
        #[Context(denormalizationContext: [AbstractNormalizer::EXTERNAL_DISCRIMINATOR => 'type'])]
        public ExternalPayload $payload,
    ) {
    }
}

#[DiscriminatorMap(typeProperty: 'kind', mapping: ['text' => ExternalTextPayload::class, 'image' => ExternalImagePayload::class])]
interface ExternalPayload
{
}

class ExternalTextPayload implements ExternalPayload
{
    public string $message;
}

class ExternalImagePayload implements ExternalPayload
{
    public string $url;
}
