<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Transport\Serialization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Constraint\Constraint;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ChainStamp;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\FailedMessageStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Stamp\SerializerStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\ValidationStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageWithInterfaceWithSerializedTypeName;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageWithSerializedTypeName;
use Symfony\Component\Messenger\Tests\Fixtures\SecondMessage;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer as SymfonySerializer;
use Symfony\Component\Serializer\SerializerInterface as SerializerComponentInterface;
use Symfony\Component\Validator\Constraints\GroupSequence;

class SerializerTest extends TestCase
{
    public function testEncodedIsDecodable()
    {
        $serializer = new Serializer();

        $decodedEnvelope = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'))));

        $this->assertEquals(new DummyMessage('Hello'), $decodedEnvelope->getMessage());
        $this->assertEquals(new SerializedMessageStamp('{"message":"Hello"}'), $decodedEnvelope->last(SerializedMessageStamp::class));
    }

    public function testEncodedWithStampsIsDecodable()
    {
        $serializer = new Serializer();

        $envelope = (new Envelope(new DummyMessage('Hello')))
            ->with(new SerializerStamp([ObjectNormalizer::GROUPS => ['foo']]))
            ->with(new ValidationStamp(['foo', 'bar']))
            ->with(new DeduplicateStamp('someKey', 42, true))
            ->with(new SerializedMessageStamp('{"message":"Hello"}'))
        ;

        $this->assertEquals($envelope, $serializer->decode($serializer->encode($envelope)));
    }

    public function testEncodedWithErrorDetailsStampIsDecodable()
    {
        $serializer = Serializer::create();

        $envelope = new Envelope(new DummyMessage('Hello'), [ErrorDetailsStamp::create(new \RuntimeException('Failure', 3, new \LogicException('Previous')))]);

        $stamp = $serializer->decode($serializer->encode($envelope))->last(ErrorDetailsStamp::class);

        $this->assertInstanceOf(ErrorDetailsStamp::class, $stamp);
        $this->assertSame(\RuntimeException::class, $stamp->getExceptionClass());
        $this->assertSame('Failure', $stamp->getExceptionMessage());
        $this->assertSame(\RuntimeException::class, $stamp->getFlattenException()->getClass());
        $this->assertSame('Failure', $stamp->getFlattenException()->getMessage());
        $this->assertSame(\LogicException::class, $stamp->getFlattenException()->getPrevious()->getClass());
        $this->assertSame('Previous', $stamp->getFlattenException()->getPrevious()->getMessage());
    }

    public function testEncodedWithErrorDetailsStampIsDecodableInXml()
    {
        $serializer = new Serializer(null, 'xml');

        $exception = new \RuntimeException('Failure', 3, new \LogicException('Previous'));
        $envelope = new Envelope(new DummyMessage('Hello'), [ErrorDetailsStamp::create($exception)]);

        $stamp = $serializer->decode($serializer->encode($envelope))->last(ErrorDetailsStamp::class);
        $flattenException = $stamp->getFlattenException();

        $this->assertSame('Failure', $flattenException->getMessage());
        $this->assertSame(3, $flattenException->getCode());
        $this->assertSame([], $flattenException->getHeaders());
        $this->assertCount(1, $flattenException->getTrace());
        $this->assertSame(__FILE__, $flattenException->getTrace()[0]['file']);
        $this->assertSame('Previous', $flattenException->getPrevious()->getMessage());
        $this->assertCount(1, $flattenException->getPrevious()->getTrace());
        $this->assertNull($flattenException->getPrevious()->getPrevious());
        $this->assertTrue($stamp->equals(ErrorDetailsStamp::create($exception)));
    }

    #[TestWith(['json'])]
    #[TestWith(['xml'])]
    public function testEncodedWithErrorDetailsStampOfAnInvalidUtf8ErrorIsDecodable(string $format)
    {
        $serializer = new Serializer(null, $format);

        $exception = new \RuntimeException("Unexpected character (\xC3) at position 0", 3, new \LogicException("Previous (\xC3) failure"));
        $envelope = new Envelope(new DummyMessage('Héllo'), [ErrorDetailsStamp::create($exception)]);

        $decodedEnvelope = $serializer->decode($serializer->encode($envelope));
        $stamp = $decodedEnvelope->last(ErrorDetailsStamp::class);

        $this->assertEquals(new DummyMessage('Héllo'), $decodedEnvelope->getMessage());
        $this->assertSame(\RuntimeException::class, $stamp->getExceptionClass());
        $this->assertSame("Unexpected character (\u{FFFD}) at position 0", $stamp->getExceptionMessage());
        $this->assertSame("Unexpected character (\u{FFFD}) at position 0", $stamp->getFlattenException()->getMessage());
        $this->assertSame("Previous (\u{FFFD}) failure", $stamp->getFlattenException()->getPrevious()->getMessage());
    }

    public function testEncodedWithErrorDetailsStampWithoutFlattenExceptionIsDecodableInXml()
    {
        $serializer = new Serializer(null, 'xml');

        $envelope = new Envelope(new DummyMessage('Hello'), [ErrorDetailsStamp::create(new RecoverableMessageHandlingException('Try again'))]);

        $stamp = $serializer->decode($serializer->encode($envelope))->last(ErrorDetailsStamp::class);

        $this->assertSame('Try again', $stamp->getExceptionMessage());
        $this->assertNull($stamp->getFlattenException());
    }

    public function testEncodedWithValidationStampIsDecodableInXml()
    {
        $serializer = new Serializer(null, 'xml');

        $stamps = [new ValidationStamp(['foo']), new ValidationStamp([]), new ValidationStamp(['foo', 'bar'])];

        $this->assertEquals($stamps, $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'), $stamps)))->all(ValidationStamp::class));
    }

    public function testEncodedWithGroupSequenceValidationStampIsDecodable()
    {
        $stamps = [new ValidationStamp(new GroupSequence(['foo', 'bar'])), new ValidationStamp(new GroupSequence(['foo']))];

        $serializer = new Serializer();
        $this->assertEquals($stamps, $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'), $stamps)))->all(ValidationStamp::class));

        $serializer = new Serializer(null, 'xml');
        $this->assertEquals($stamps, $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'), $stamps)))->all(ValidationStamp::class));
    }

    #[DataProvider('provideMessageStamps')]
    public function testEncodedWithMessageStampIsDecodable(string $format, StampInterface $stamp)
    {
        $serializer = new Serializer(null, $format);

        $decoded = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('first'), [$stamp])));

        $this->assertEquals(new DummyMessage('first'), $decoded->getMessage());
        $this->assertEquals([$stamp], $decoded->all($stamp::class));
    }

    public static function provideMessageStamps(): iterable
    {
        foreach (['json', 'xml'] as $format) {
            yield $format.' one message' => [$format, new ChainStamp(new DummyMessage('second'))];
            yield $format.' messages' => [$format, new ChainStamp(new SecondMessage(), new DummyMessage('third'))];
            yield $format.' envelopes' => [$format, new ChainStamp(
                new Envelope(new DummyMessage('second'), [new DelayStamp(1000)]),
                new Envelope(new SecondMessage(), [new BusNameStamp('other_bus'), new ValidationStamp(['foo']), new ValidationStamp([]), new ValidationStamp(['foo', 'bar'])]),
                new Envelope(new DummyMessage('fourth'), [new ChainStamp(new DummyMessage('fifth'))]),
            )];
            yield $format.' chain with a failure message' => [$format, new ChainStamp(new Envelope(new DummyMessage('second'), [new DispatchOnFailureStamp(new SecondMessage())]))];
            yield $format.' failure message' => [$format, new DispatchOnFailureStamp(new DummyMessage('failure'))];
            yield $format.' failure envelope with one stamp' => [$format, new DispatchOnFailureStamp(new Envelope(new SecondMessage(), [new DelayStamp(1000)]))];
            yield $format.' failure envelope' => [$format, new DispatchOnFailureStamp(new Envelope(new DummyMessage('failure'), [new BusNameStamp('other_bus'), new ValidationStamp(['foo']), new ChainStamp(new SecondMessage())]))];
            yield $format.' failed message' => [$format, new FailedMessageStamp(new DummyMessage('failed'))];
            yield $format.' failed message without properties' => [$format, new FailedMessageStamp(new SecondMessage())];
        }
    }

    public function testDecodingFailsWithAFailureMessageThatIsNotAStamp()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.DispatchOnFailureStamp::class => json_encode([['type' => SecondMessage::class, 'message' => [], 'stamps' => [['type' => DummyMessage::class, 'stamp' => ['message' => 'injected']]]]]),
            ],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame(\sprintf('Could not decode stamp: "%s" is not a "%s".', DummyMessage::class, StampInterface::class), $envelope->getMessage()->getMessage());
    }

    public function testDecodingFailsWithAChainedMessageThatIsNotAStamp()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.ChainStamp::class => json_encode([['messages' => [['type' => SecondMessage::class, 'message' => [], 'stamps' => [['type' => DummyMessage::class, 'stamp' => ['message' => 'injected']]]]]]]),
            ],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame(\sprintf('Could not decode stamp: "%s" is not a "%s".', DummyMessage::class, StampInterface::class), $envelope->getMessage()->getMessage());
    }

    public function testDecodingDropsTheNonSendableStampsOfAChainedMessage()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.ChainStamp::class => json_encode([['messages' => [['type' => SecondMessage::class, 'message' => [], 'stamps' => [['type' => ReceivedStamp::class, 'stamp' => ['transportName' => 'injected']]]]]]]),
            ],
        ]);

        $this->assertInstanceOf(DummyMessage::class, $envelope->getMessage());
        $this->assertEquals([new SecondMessage()], $envelope->last(ChainStamp::class)->getMessages());
    }

    public function testDecodedChainedSerializerStampSkipsCodeAffectingContextOptions()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.ChainStamp::class => json_encode([['messages' => [['type' => SecondMessage::class, 'message' => [], 'stamps' => [['type' => SerializerStamp::class, 'stamp' => ['context' => [
                    AbstractNormalizer::CALLBACKS => ['message' => [DummySymfonySerializerCallback::class, 'shout']],
                    DateTimeNormalizer::FORMAT_KEY => 'Y-m-d',
                ]]]]]]]]),
            ],
        ]);

        $this->assertSame([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'], $envelope->last(ChainStamp::class)->getMessages()[0]->last(SerializerStamp::class)->getContext());
    }

    public function testSerializedMessageStampIsUsedForEncoding()
    {
        $serializer = new Serializer();

        $encoded = $serializer->encode(
            new Envelope(new DummyMessage(''), [new SerializedMessageStamp('{"message":"Hello"}')])
        );

        $this->assertSame('{"message":"Hello"}', $encoded['body'] ?? null);
    }

    public function testSerializedMessageStampIsUsedBySerializersThatEncodeLikeTheDecodingOne()
    {
        $symfonySerializer = new SymfonySerializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $serializer = new Serializer($symfonySerializer);

        $envelope = $serializer->decode(['body' => '{"message": "Hello"}', 'headers' => ['type' => DummyMessage::class]]);

        $this->assertSame('{"message": "Hello"}', $serializer->encode($envelope)['body']);
        $this->assertSame('{"message": "Hello"}', (new Serializer($symfonySerializer))->encode($envelope)['body']);
    }

    public function testSerializedMessageStampIsNotUsedBySerializersThatEncodeDifferently()
    {
        $symfonySerializer = new SymfonySerializer([new ObjectNormalizer()], [new XmlEncoder(), new JsonEncoder()]);

        $envelope = (new Serializer($symfonySerializer))->decode(['body' => '{"message": "Hello"}', 'headers' => ['type' => DummyMessage::class]]);

        $this->assertSame('{"message":"Hello"}', (new Serializer())->encode($envelope)['body']);
        $this->assertSame("{\n    \"message\": \"Hello\"\n}", (new Serializer($symfonySerializer, 'json', [JsonEncode::OPTIONS => \JSON_PRETTY_PRINT]))->encode($envelope)['body']);

        $xmlSerializer = new Serializer($symfonySerializer, 'xml');
        $this->assertEquals(new DummyMessage('Hello'), $xmlSerializer->decode($xmlSerializer->encode($envelope))->getMessage());
    }

    public function testSerializedMessageStampIsNotUsedWhenTheMessageWasReplaced()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode(['body' => '{"message": "Hello"}', 'headers' => ['type' => DummyMessage::class]]);
        $stamps = array_merge(...array_values($envelope->all()));

        $this->assertSame('{"message": "Hello"}', $serializer->encode($envelope->with(new ReceivedStamp('transport')))['body']);

        $encoded = $serializer->encode(new Envelope(new DummySymfonySerializerUpcastedMessage('Hello', 'EUR'), $stamps));

        $this->assertSame(DummySymfonySerializerUpcastedMessage::class, $encoded['headers']['type']);
        $this->assertSame('{"message":"Hello","currency":"EUR"}', $encoded['body']);
        $this->assertEquals(new DummySymfonySerializerUpcastedMessage('Hello', 'EUR'), $serializer->decode($encoded)->getMessage());

        $encoded = $serializer->encode(new Envelope(new DummyMessage('Bye'), $stamps));

        $this->assertSame('{"message":"Bye"}', $encoded['body']);
        $this->assertEquals(new DummyMessage('Bye'), $serializer->decode($encoded)->getMessage());
    }

    public function testEncodedIsHavingTheBodyAndTypeHeader()
    {
        $serializer = new Serializer();

        $encoded = $serializer->encode(new Envelope(new DummyMessage('Hello')));

        $this->assertArrayHasKey('body', $encoded);
        $this->assertArrayHasKey('headers', $encoded);
        $this->assertArrayHasKey('type', $encoded['headers']);
        $this->assertSame(DummyMessage::class, $encoded['headers']['type']);
        $this->assertSame('application/json', $encoded['headers']['Content-Type']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageType()
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: The "%s::getMessageType()" method is deprecated, "%s" does not need it when it signs every message.', Serializer::class, SigningSerializer::class));

        $serializer = new Serializer();

        $this->assertSame(DummyMessage::class, $serializer->getMessageType($serializer->encode(new Envelope(new DummyMessage('Hello')))));
        $this->assertNull($serializer->getMessageType(['body' => '{}']));
        $this->assertNull($serializer->getMessageType(['body' => '{}', 'headers' => []]));
        $this->assertNull($serializer->getMessageType(['body' => '{}', 'headers' => ['type' => [DummyMessage::class]]]));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeResolvesLogicalTypeViaTypeToClassMap()
    {
        $serializer = new Serializer(typeToClassMap: ['dummy.message' => DummyMessageWithSerializedTypeName::class]);

        $encoded = $serializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('Hello')));

        $this->assertSame('dummy.message', $encoded['headers']['type']);
        $this->assertSame(DummyMessageWithSerializedTypeName::class, $serializer->getMessageType($encoded));
    }

    public function testUsesTheCustomFormatAndContext()
    {
        $message = new DummyMessage('Foo');

        $serializer = $this->createMock(SerializerComponentInterface::class);
        $serializer->expects($this->once())->method('serialize')->with($message, 'csv', ['foo' => 'bar', Serializer::MESSENGER_SERIALIZATION_CONTEXT => true])->willReturn('Yay');
        $serializer->expects($this->once())->method('deserialize')->with('Yay', DummyMessage::class, 'csv', ['foo' => 'bar', Serializer::MESSENGER_SERIALIZATION_CONTEXT => true])->willReturn($message);

        $encoder = new Serializer($serializer, 'csv', ['foo' => 'bar']);

        $encoded = $encoder->encode(new Envelope($message));
        $decoded = $encoder->decode($encoded);

        $this->assertSame('Yay', $encoded['body']);
        $this->assertSame($message, $decoded->getMessage());
    }

    public function testEncodedWithSymfonySerializerForStamps()
    {
        $serializer = new Serializer(
            $symfonySerializer = $this->createMock(SerializerComponentInterface::class)
        );

        $envelope = (new Envelope($message = new DummyMessage('test')))
            ->with(new SerializerStamp([ObjectNormalizer::GROUPS => ['foo']]))
            ->with(new ValidationStamp(['foo', 'bar']));

        $series = [
            [$this->anything()],
            [$this->anything()],
            [$message, 'json', [
                ObjectNormalizer::GROUPS => ['foo'],
                Serializer::MESSENGER_SERIALIZATION_CONTEXT => true,
            ]],
        ];

        $symfonySerializer
            ->expects($this->exactly(3))
            ->method('serialize')
            ->willReturnCallback(function (...$args) use (&$series) {
                $expectedArgs = array_shift($series);

                if ($expectedArgs[0] instanceof Constraint) {
                    $expectedArgs[0]->evaluate($args);
                } else {
                    $this->assertSame($expectedArgs, $args);
                }

                return '{}';
            })
        ;

        $encoded = $serializer->encode($envelope);

        $this->assertArrayHasKey('body', $encoded);
        $this->assertArrayHasKey('headers', $encoded);
        $this->assertArrayHasKey('type', $encoded['headers']);
        $this->assertArrayHasKey('X-Message-Stamp-'.SerializerStamp::class, $encoded['headers']);
        $this->assertArrayHasKey('X-Message-Stamp-'.ValidationStamp::class, $encoded['headers']);
    }

    public function testDecodeWithSymfonySerializerStamp()
    {
        $serializer = new Serializer(
            $symfonySerializer = $this->createMock(SerializerComponentInterface::class)
        );

        $series = [
            [
                ['[{"context":{"groups":["foo"]}}]', SerializerStamp::class.'[]', 'json', [Serializer::MESSENGER_SERIALIZATION_CONTEXT => true]],
                [new SerializerStamp(['groups' => ['foo']])],
            ],
            [
                ['{}', DummyMessage::class, 'json', [ObjectNormalizer::GROUPS => ['foo'], Serializer::MESSENGER_SERIALIZATION_CONTEXT => true]],
                new DummyMessage('test'),
            ],
        ];

        $symfonySerializer
            ->expects($this->exactly(2))
            ->method('deserialize')
            ->willReturnCallback(function (...$args) use (&$series) {
                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $serializer->decode([
            'body' => '{}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.SerializerStamp::class => '[{"context":{"groups":["foo"]}}]',
            ],
        ]);
    }

    public function testLastSerializerStampIsUsedForEncodingAndDecoding()
    {
        if (!class_exists(AttributeLoader::class)) {
            $this->markTestSkipped('The "AttributeLoader" class from symfony/serializer 6.4 is required.');
        }

        $symfonySerializer = new SymfonySerializer([new ArrayDenormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))], [new JsonEncoder()]);
        $serializer = new Serializer($symfonySerializer);
        $message = new DummySymfonySerializerGroupedMessage('Hello');
        $stamps = [
            new SerializerStamp([AbstractNormalizer::GROUPS => ['other']]),
            new SerializerStamp([AbstractNormalizer::GROUPS => ['dummy']]),
        ];

        $encoded = $serializer->encode(new Envelope($message, $stamps));

        $this->assertSame('{"message":"Hello"}', $encoded['body']);

        $decoded = $serializer->decode($encoded);

        $this->assertEquals($message, $decoded->getMessage());
        $this->assertEquals($stamps, $decoded->all(SerializerStamp::class));
    }

    public function testStampsIgnoreTheAttributeSelectionOfTheContext()
    {
        if (!class_exists(AttributeLoader::class)) {
            $this->markTestSkipped('The "AttributeLoader" class from symfony/serializer 6.4 is required.');
        }

        $symfonySerializer = new SymfonySerializer([new ArrayDenormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))], [new JsonEncoder()]);
        $serializer = new Serializer($symfonySerializer, 'json', [
            AbstractNormalizer::GROUPS => ['dummy'],
            AbstractNormalizer::ATTRIBUTES => ['message'],
            AbstractNormalizer::IGNORED_ATTRIBUTES => ['busName'],
        ]);

        $encoded = $serializer->encode(new Envelope(new DummySymfonySerializerGroupedMessage('Hello'), [new BusNameStamp('the_bus')]));

        $this->assertSame('{"message":"Hello"}', $encoded['body']);
        $this->assertSame('[{"busName":"the_bus"}]', $encoded['headers']['X-Message-Stamp-'.BusNameStamp::class]);
        $this->assertEquals([new BusNameStamp('the_bus')], $serializer->decode($encoded)->all(BusNameStamp::class));
    }

    public function testDecodingFailsWithBadFormat()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{foo',
            'headers' => ['type' => 'stdClass'],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    #[DataProvider('getMissingKeyTests')]
    public function testDecodingFailsWithMissingKeys(array $data)
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode($data);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public static function getMissingKeyTests(): iterable
    {
        yield 'no_body' => [['headers' => ['type' => 'bar']]];
        yield 'body_not_a_string' => [['body' => ['foo'], 'headers' => ['type' => 'bar']]];
        yield 'no_headers' => [['body' => '{}']];
        yield 'no_headers_type' => [['body' => '{}', 'headers' => ['foo' => 'bar']]];
        yield 'headers_type_not_a_string' => [['body' => '{}', 'headers' => ['type' => ['bar']]]];
    }

    public function testDecodingFailsWithBadClass()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{}',
            'headers' => ['type' => 'NonExistentClass'],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testEncodedSkipsNonEncodeableStamps()
    {
        $serializer = new Serializer();

        $envelope = new Envelope(new DummyMessage('Hello'), [
            new DummySymfonySerializerNonSendableStamp(),
        ]);

        $encoded = $serializer->encode($envelope);
        $this->assertStringNotContainsString('DummySymfonySerializerNonSendableStamp', print_r($encoded['headers'], true));
    }

    public function testEncodedHandledStampsKeepTheHandlerNamesButNotTheResults()
    {
        $serializer = new Serializer();

        $result = new \stdClass();
        $result->self = $result;

        $envelope = new Envelope(new DummyMessage('Hello'), [
            new HandledStamp($result, 'handler_a'),
            new HandledStamp('result', 'handler_b'),
        ]);

        $decodedEnvelope = $serializer->decode($serializer->encode($envelope));

        $this->assertEquals([new HandledStamp(null, 'handler_a'), new HandledStamp(null, 'handler_b')], $decodedEnvelope->all(HandledStamp::class));
    }

    public function testDecodingFailedConstructorDeserialization()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{}',
            'headers' => ['type' => DummySymfonySerializerInvalidConstructor::class],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingStampFailedDeserialization()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.SerializerStamp::class => '[{}]',
            ],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testEncodeUsesTypeToClassMapForType()
    {
        $serializer = new Serializer(typeToClassMap: ['custom.type' => DummyMessage::class]);

        $encoded = $serializer->encode(new Envelope(new DummyMessage('Hello')));

        $this->assertSame('custom.type', $encoded['headers']['type']);
    }

    public function testDecodeUsesTypeToClassMapForDeserialization()
    {
        $serializer = new Serializer(typeToClassMap: ['custom.type' => DummyMessage::class]);

        $decodedEnvelope = $serializer->decode([
            'body' => '{"message":"Hello"}',
            'headers' => ['type' => 'custom.type'],
        ]);

        $this->assertInstanceOf(DummyMessage::class, $decodedEnvelope->getMessage());
        $this->assertSame('Hello', $decodedEnvelope->getMessage()->getMessage());
    }

    public function testTypeToClassMapAliasesDecodeToSameClassWhileEncodeUsesCanonicalName()
    {
        $serializer = new Serializer(typeToClassMap: [
            'legacy.type' => DummyMessage::class,
            'current.type' => DummyMessage::class,
        ]);

        foreach (['legacy.type', 'current.type'] as $type) {
            $decoded = $serializer->decode(['body' => '{"message":"Hello"}', 'headers' => ['type' => $type]]);
            $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
        }

        $encoded = $serializer->encode(new Envelope(new DummyMessage('Hello')));
        $this->assertSame('current.type', $encoded['headers']['type']);
    }

    public function testEncodeDecodeWithTypeToClassMap()
    {
        $serializer = new Serializer(typeToClassMap: ['custom.type' => DummyMessage::class]);

        $envelope = new Envelope(new DummyMessage('Hello'));
        $encoded = $serializer->encode($envelope);

        $this->assertSame('custom.type', $encoded['headers']['type']);

        $decodedEnvelope = $serializer->decode($encoded);

        $this->assertEquals(new DummyMessage('Hello'), $decodedEnvelope->getMessage());
    }

    public function testEncodeFallsBackToFqcnWhenNotInMap()
    {
        $serializer = new Serializer(typeToClassMap: ['other.type' => 'SomeOtherClass']);

        $encoded = $serializer->encode(new Envelope(new DummyMessage('Hello')));

        $this->assertSame(DummyMessage::class, $encoded['headers']['type']);
    }

    public function testDecodeFallsBackToHeaderTypeWhenNotInMap()
    {
        $serializer = new Serializer(typeToClassMap: ['other.type' => 'SomeOtherClass']);

        $decodedEnvelope = $serializer->decode([
            'body' => '{"message":"Hello"}',
            'headers' => ['type' => DummyMessage::class],
        ]);

        $this->assertInstanceOf(DummyMessage::class, $decodedEnvelope->getMessage());
    }

    public function testEncodeUsesSerializedTypeNameFromAttribute()
    {
        $serializer = new Serializer();

        $encoded = $serializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('Hello')));

        $this->assertSame('dummy.message', $encoded['headers']['type']);
    }

    public function testEncodeUsesSerializedTypeNameFromInterfaceAttribute()
    {
        $serializer = new Serializer();

        $encoded = $serializer->encode(new Envelope(new DummyMessageWithInterfaceWithSerializedTypeName('Hello')));

        $this->assertSame('dummy.interface.message', $encoded['headers']['type']);
    }

    public function testTypeToClassMapTakesPrecedenceOverAttribute()
    {
        $serializer = new Serializer(typeToClassMap: ['map.type' => DummyMessageWithSerializedTypeName::class]);

        $encoded = $serializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('Hello')));

        $this->assertSame('map.type', $encoded['headers']['type']);
    }

    public function testEncodedWithAttributeIsDecodableWithMap()
    {
        // Encode with attribute detection (no map)
        $encoderSerializer = new Serializer();
        $encoded = $encoderSerializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('Hello')));

        $this->assertSame('dummy.message', $encoded['headers']['type']);

        // Decode with map
        $decoderSerializer = new Serializer(typeToClassMap: ['dummy.message' => DummyMessageWithSerializedTypeName::class]);
        $decodedEnvelope = $decoderSerializer->decode($encoded);

        $this->assertInstanceOf(DummyMessageWithSerializedTypeName::class, $decodedEnvelope->getMessage());
        $this->assertSame('Hello', $decodedEnvelope->getMessage()->getMessage());
    }

    public function testDecodingFailureKeepsDecodedStampsOnTheWrappedEnvelope()
    {
        $serializer = new Serializer();

        // a payload whose stamps decode fine but whose body cannot be deserialized
        $encodedEnvelope = [
            'body' => '{}',
            'headers' => [
                'type' => DummyMessageWithPrivateConstructorProperty::class,
                'X-Message-Stamp-'.RedeliveryStamp::class => '[{"retryCount":2,"redeliveredAt":"2026-08-03T11:47:47+00:00"}]',
                'Content-Type' => 'application/json',
            ],
        ];

        $envelope = $serializer->decode($encodedEnvelope);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());

        $redeliveryStamp = $envelope->last(RedeliveryStamp::class);
        $this->assertNotNull($redeliveryStamp, 'Stamps decoded from headers must be kept on the wrapper envelope, otherwise the retry counter resets on every redelivery.');
        $this->assertSame(2, $redeliveryStamp->getRetryCount());
    }

    #[DataProvider('provideEnvelopesThatFailToDecodeWithARedeliveryStamp')]
    public function testDecodingFailureKeepsTheStampsThatDecode(array $encodedEnvelope)
    {
        $envelope = (new Serializer())->decode($encodedEnvelope);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame(2, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
    }

    public static function provideEnvelopesThatFailToDecodeWithARedeliveryStamp(): iterable
    {
        $headers = [
            'type' => DummyMessage::class,
            'X-Message-Stamp-'.RedeliveryStamp::class => '[{"retryCount":2,"redeliveredAt":"2026-08-03T11:47:47+00:00"}]',
        ];

        yield 'empty body' => [['body' => '', 'headers' => $headers]];
        yield 'body "0"' => [['body' => '0', 'headers' => $headers]];
        yield 'no type header' => [['body' => '{"message":"hello"}', 'headers' => array_diff_key($headers, ['type' => true])]];
        yield 'stamp class not found' => [['body' => '{"message":"hello"}', 'headers' => $headers + ['X-Message-Stamp-App\NonExistentStamp' => '[{}]']]];
        yield 'stamp header that is not a stamp' => [['body' => '{"message":"hello"}', 'headers' => $headers + ['X-Message-Stamp-'.DummyMessage::class => '[{"message":"injected"}]']]];
        yield 'stamp that cannot be decoded' => [['body' => '{"message":"hello"}', 'headers' => $headers + ['X-Message-Stamp-'.SerializerStamp::class => '[{}]']]];
    }

    public function testEncodingDecodeFailureWrapperReemitsOriginalPayload()
    {
        $serializer = new Serializer();

        $originalEncoded = [
            'body' => '{"some":"payload"}',
            'headers' => ['type' => 'App\NonExistentMessage', 'Content-Type' => 'application/json'],
        ];

        $wrapperEnvelope = $serializer->decode($originalEncoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $wrapperEnvelope->getMessage());

        $reEncoded = $serializer->encode($wrapperEnvelope->with(new RedeliveryStamp(1)));

        $this->assertSame($originalEncoded['body'], $reEncoded['body'], 'Re-sending a decode-failure wrapper must re-emit the original payload.');
        $this->assertSame('App\NonExistentMessage', $reEncoded['headers']['type'], 'The original type header must be preserved so a later decode can succeed after a fix.');
        $this->assertArrayHasKey('X-Message-Stamp-'.RedeliveryStamp::class, $reEncoded['headers'], 'Current stamps must be in the headers so the retry counter survives.');
    }

    public function testEncodingDecodeFailureWrapperWithoutOriginalHeaders()
    {
        $serializer = new Serializer();

        // PhpSerializer::encode() returns a body without any headers
        $envelope = new Envelope(new MessageDecodingFailedException('Could not decode message', 0, null, ['body' => 'a:0:{}']));

        $reEncoded = $serializer->encode($envelope);

        $this->assertSame('a:0:{}', $reEncoded['body']);
        $this->assertSame(MessageDecodingFailedException::class, $reEncoded['headers']['type']);
        $this->assertArrayNotHasKey('Content-Type', $reEncoded['headers'], 'The content type must not describe a body encoded by another serializer.');
    }

    public function testEncodingDecodeFailureWrapperWithoutOriginalBody()
    {
        $serializer = new Serializer();

        $envelope = new Envelope(new MessageDecodingFailedException('Could not decode message', 0, null, ['headers' => ['type' => 'App\NonExistentMessage']]));

        $reEncoded = $serializer->encode($envelope);

        $this->assertStringContainsString('Could not decode message', $reEncoded['body']);
        $this->assertSame(MessageDecodingFailedException::class, $reEncoded['headers']['type'], 'Without an original body, the headers must describe the body that was actually encoded.');
        $this->assertSame('application/json', $reEncoded['headers']['Content-Type']);
        $body = json_decode($reEncoded['body'], true);
        $this->assertArrayNotHasKey('trace', $body, 'The stack trace holds the arguments of every call and must be left out.');
        $this->assertArrayHasKey('traceAsString', $body);
    }

    public function testDecodingTheFailureOfAnEnvelopeWithoutTypeCarriesThatEnvelope()
    {
        $serializer = new Serializer();
        $encodedEnvelope = $serializer->encode(new Envelope(new DummyMessage('Hello')));
        unset($encodedEnvelope['headers']['type']);

        $reEncoded = $serializer->encode($serializer->decode($encodedEnvelope)->with(new RedeliveryStamp(1)));
        $envelope = $serializer->decode($reEncoded);
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame('Encoded envelope does not have a "type" header.', $failure->getMessage());
        $this->assertSame(['body' => $encodedEnvelope['body'], 'headers' => array_diff_key($reEncoded['headers'], ['type' => true])], $failure->encodedEnvelope);
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
    }

    public function testDecodingNeverDeserializesADecodingFailure()
    {
        $encodedEnvelope = [
            'body' => json_encode(['message' => 'Cannot decode.', 'code' => 0, 'previous' => null, 'encodedEnvelope' => ['body' => '{"message":"Hello"}', 'headers' => ['type' => DummyMessage::class]]]),
            'headers' => ['type' => MessageDecodingFailedException::class, 'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"other_bus"}]'],
        ];

        $envelope = (new Serializer())->decode($encodedEnvelope);
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame('Encoded envelope does not have a "type" header.', $failure->getMessage());
        $this->assertSame(['body' => $encodedEnvelope['body'], 'headers' => array_diff_key($encodedEnvelope['headers'], ['type' => true])], $failure->encodedEnvelope);
        $this->assertSame('other_bus', $envelope->last(BusNameStamp::class)?->getBusName());
    }

    public function testDecodingFailsWithAStampHeaderThatDoesNotFitTheStamp()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.ValidationStamp::class => '[{"groups":"foo"}]',
            ],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithABodyThatDoesNotFitTheMessage()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":["hello"]}',
            'headers' => ['type' => DummyMessage::class],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithAStampHeaderThatIsNotAStamp()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.DummyMessage::class => '[{"message":"injected"}]',
            ],
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame(\sprintf('Could not decode stamp: "%s" is not a "%s".', DummyMessage::class, StampInterface::class), $envelope->getMessage()->getMessage());
    }

    public function testDecodedSkipsNonSendableStamps()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.ReceivedStamp::class => '[{"transportName":"injected"}]',
                'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"the_bus"}]',
            ],
        ]);

        $this->assertNull($envelope->last(ReceivedStamp::class));
        $this->assertEquals([new BusNameStamp('the_bus')], $envelope->all(BusNameStamp::class));
    }

    public function testDecodedSerializerStampSkipsCodeAffectingContextOptions()
    {
        $serializer = new Serializer();

        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.SerializerStamp::class => json_encode([['context' => [
                    AbstractNormalizer::CALLBACKS => ['message' => [DummySymfonySerializerCallback::class, 'shout']],
                    AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => [DummySymfonySerializerCallback::class, 'shout'],
                    AbstractObjectNormalizer::MAX_DEPTH_HANDLER => [DummySymfonySerializerCallback::class, 'shout'],
                    XmlEncoder::LOAD_OPTIONS => \LIBXML_NOENT,
                    DateTimeNormalizer::FORMAT_KEY => 'Y-m-d',
                ]]]),
            ],
        ]);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertSame([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d'], $envelope->last(SerializerStamp::class)->getContext());
    }
}
class DummySymfonySerializerNonSendableStamp implements NonSendableStampInterface
{
}
class DummySymfonySerializerUpcastedMessage
{
    public function __construct(
        public string $message,
        public string $currency,
    ) {
    }
}
class DummySymfonySerializerInvalidConstructor
{
    public function __construct(string $missingArgument)
    {
    }
}
class DummyMessageWithPrivateConstructorProperty
{
    public function __construct(private readonly string $secret)
    {
    }
}

class DummySymfonySerializerGroupedMessage
{
    #[Groups(['dummy'])]
    public string $message;

    public function __construct(string $message)
    {
        $this->message = $message;
    }
}
class DummySymfonySerializerCallback
{
    public static function shout(...$arguments): string
    {
        return strtoupper($arguments[0]);
    }
}
