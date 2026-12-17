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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\InvalidMessageSignatureException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Tests\Fixtures\ChildDummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageEnum;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageInterface;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageWithSerializedTypeName;
use Symfony\Component\Messenger\Tests\Fixtures\DummyStampHoldingAnObject;
use Symfony\Component\Messenger\Transport\Serialization\MessageTypeAwareSerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;

class SigningSerializerTest extends TestCase
{
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeAddsSignatureHeadersWhenTypeIsSigned()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $envelope = new Envelope(new DummyMessage('hello'));

        $encoded = $serializer->encode($envelope);

        $this->assertArrayHasKey('headers', $encoded);
        $this->assertArrayHasKey('Body-Sign', $encoded['headers']);
        $this->assertArrayHasKey('Sign-Algo', $encoded['headers']);
        $this->assertSame('sha256', $encoded['headers']['Sign-Algo']);
        $this->assertNotEmpty($encoded['headers']['Body-Sign']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeDoesNotAddSignatureForUnsignedType()
    {
        $serializer = $this->createSerializer([]);
        $envelope = new Envelope(new DummyMessage('hello'));

        $encoded = $serializer->encode($envelope);

        $this->assertArrayNotHasKey('headers', $encoded);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsValidSignature()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $envelope = new Envelope(new DummyMessage('hello'));
        $encoded = $serializer->encode($envelope);

        $decoded = $serializer->decode($encoded);
        $this->assertInstanceOf(Envelope::class, $decoded);
        $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignature()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $inner = new PhpSerializer();
        $envelope = new Envelope(new DummyMessage('hello'));
        $encoded = $inner->encode($envelope);

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsInvalidSignature()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $envelope = new Envelope(new DummyMessage('hello'));
        $encoded = $serializer->encode($envelope);
        $encoded['headers']['Body-Sign'] = 'tampered';

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeDoesNotInvokeInnerSerializerWhenSignatureIsInvalid()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public bool $decoded = false;

            public function getMessageType(array $encodedEnvelope): ?string
            {
                return DummyMessage::class;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->decoded = true;

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant'];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $envelope = $serializer->decode(['body' => 'irrelevant', 'headers' => ['Body-Sign' => 'tampered', 'Sign-Algo' => 'sha256']]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());

        $this->assertFalse($inner->decoded, 'The inner serializer must not be invoked when a signed message has an invalid signature.');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsNonStringSignature()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $envelope = new Envelope(new DummyMessage('hello'));
        $encoded = $serializer->encode($envelope);
        $encoded['headers']['Body-Sign'] = [$encoded['headers']['Body-Sign']];

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureBeforeInvokingTypeAwareInnerSerializer()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public bool $decoded = false;

            public function getMessageType(array $encodedEnvelope): ?string
            {
                return $encodedEnvelope['headers']['type'] ?? null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->decoded = true;

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant', 'headers' => ['type' => $envelope->getMessage()::class]];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $envelope = $serializer->decode(['body' => 'irrelevant', 'headers' => ['type' => DummyMessage::class]]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());

        $this->assertFalse($inner->decoded, 'A signed message arriving without a signature must be rejected before the inner serializer is invoked.');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeDoesNotRejectUnsignedTypeReportedByTypeAwareInnerSerializer()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public function getMessageType(array $encodedEnvelope): ?string
            {
                return $encodedEnvelope['headers']['type'] ?? null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant', 'headers' => ['type' => $envelope->getMessage()::class]];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', []);

        // a stray (and here invalid) signature on a type that is not configured for signing is ignored
        $decoded = $serializer->decode(['body' => 'irrelevant', 'headers' => ['type' => DummyMessage::class, 'Body-Sign' => 'not-a-valid-signature', 'Sign-Algo' => 'sha256']]);
        $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureOfTheDecodedMessageWhateverTheReportedType()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public function getMessageType(array $encodedEnvelope): ?string
            {
                return \stdClass::class;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant'];
            }
        };

        $envelope = (new SigningSerializer($inner, 'secret-key', [DummyMessage::class]))->decode(['body' => 'irrelevant', 'headers' => []]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame(\sprintf('Message "%s" requires a signature but none was found.', DummyMessage::class), $envelope->getMessage()->getPrevious()->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeDoesNotRejectUnknownTypeWhenNoMessageTypeRequiresSignature()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public function getMessageType(array $encodedEnvelope): ?string
            {
                return null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant'];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', []);

        $decoded = $serializer->decode(['body' => 'irrelevant']);

        $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodePassesHeadersThroughWhenNoMessageTypeRequiresSignature()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public array $receivedHeaders = [];

            public function getMessageType(array $encodedEnvelope): ?string
            {
                return null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->receivedHeaders = $encodedEnvelope['headers'] ?? [];

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant'];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', []);

        $decoded = $serializer->decode(['body' => 'irrelevant', 'headers' => ['Body-Sign' => 'not-a-valid-signature', 'Sign-Algo' => 'sha256']]);

        $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
        $this->assertSame(['Body-Sign' => 'not-a-valid-signature', 'Sign-Algo' => 'sha256'], $inner->receivedHeaders);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMessageWithoutSignatureWhenTypeAwareInnerSerializerCannotDetermineType()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public bool $decoded = false;

            public function getMessageType(array $encodedEnvelope): ?string
            {
                return null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->decoded = true;

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'irrelevant'];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $envelope = $serializer->decode(['body' => 'irrelevant']);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());

        $this->assertFalse($inner->decoded, 'A message whose type cannot be determined and that carries no signature must not be decoded.');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsValidSignatureRegardlessOfReportedType()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public function getMessageType(array $encodedEnvelope): ?string
            {
                return null; // not consulted: a valid signature is enough
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'the-body'];
            }
        };

        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $decoded = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'))));
        $this->assertInstanceOf(DummyMessage::class, $decoded->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeSignsWhenSignedTypeIsInterfaceImplementedByMessage()
    {
        $serializer = $this->createSerializer([DummyMessageInterface::class]);
        $envelope = new Envelope(new DummyMessage('hello'));

        $encoded = $serializer->encode($envelope);

        $this->assertArrayHasKey('headers', $encoded);
        $this->assertArrayHasKey('Body-Sign', $encoded['headers']);
        $this->assertArrayHasKey('Sign-Algo', $encoded['headers']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeVerifiesWhenSignedTypeIsParentClassOfMessage()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);

        // Encode with signature by using the SigningSerializer against a child instance
        $encoded = $serializer->encode(new Envelope(new ChildDummyMessage('child')));

        // Tamper by removing signature to ensure verification occurs for child type
        unset($encoded['headers']['Body-Sign']);

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureForMessageWithSerializedTypeName()
    {
        $inner = new Serializer(typeToClassMap: ['dummy.message' => DummyMessageWithSerializedTypeName::class]);
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessageWithSerializedTypeName::class]);

        $encoded = $serializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('hello')));

        $this->assertSame('dummy.message', $encoded['headers']['type']);
        $this->assertArrayHasKey('Body-Sign', $encoded['headers']);

        unset($encoded['headers']['Body-Sign'], $encoded['headers']['Sign-Algo']);

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureWhenInnerSerializerUsesTypeToClassMap()
    {
        $inner = new Serializer(typeToClassMap: ['dummy.mapped' => DummyMessage::class]);
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $this->assertSame('dummy.mapped', $encoded['headers']['type']);
        $this->assertArrayHasKey('Body-Sign', $encoded['headers']);

        unset($encoded['headers']['Body-Sign'], $encoded['headers']['Sign-Algo']);

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public function testDecodeRejectsATamperedTypeHeader()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['type'] = ChildDummyMessage::class;

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public function testDecodeRejectsAGraftedStampHeader()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['X-Message-Stamp-'.BusNameStamp::class] = '[{"busName":"other_bus"}]';

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public function testDecodeIgnoresHeadersThatDoNotDescribeTheMessage()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['Content-Type'] = 'application/x-something-else';
        $encoded['headers']['x-death'] = 'added by the broker';

        $decoded = $serializer->decode($encoded);

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
    }

    public function testDecodeAcceptsSignedHeadersInAnyOrder()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello'), [new BusNameStamp('the_bus')]));
        $encoded['headers'] = array_reverse($encoded['headers'], true);

        $decoded = $serializer->decode($encoded);

        $this->assertSame('the_bus', $decoded->last(BusNameStamp::class)->getBusName());
    }

    public function testEncodeMarksTheSignatureAsCoveringTheHeaders()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsABodyOnlySignature()
    {
        $inner = new Serializer();
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $decoded = $serializer->decode(self::signBodyOnly($inner->encode(new Envelope(new DummyMessage('hello')))));

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsTamperedHeadersOnABodyOnlySignature()
    {
        $inner = new Serializer();
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);
        $encoded = self::signBodyOnly($inner->encode(new Envelope(new DummyMessage('hello'))));
        $encoded['headers']['type'] = ChildDummyMessage::class;

        // messages signed before the headers were covered keep working, headers included
        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(ChildDummyMessage::class, $decoded->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsASignatureStrippedOfItsMarker()
    {
        $serializer = $this->createJsonSerializer([DummyMessage::class]);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['Body-Sign'] = substr($encoded['headers']['Body-Sign'], \strlen('v2:'));
        $encoded['headers']['type'] = ChildDummyMessage::class;

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsAHeaderCoveringSignatureReplayedAsBodyOnly()
    {
        $serializer = $this->createJsonSerializer([DummyMessage::class]);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        // the signed payload is built from public data: replay it as the body of a message bearing a body-only signature
        $forged = [
            'body' => serialize([$encoded['body'], ['type' => $encoded['headers']['type']]]),
            'headers' => [
                'type' => ChildDummyMessage::class,
                'Body-Sign' => substr($encoded['headers']['Body-Sign'], \strlen('v2:')),
            ],
        ];

        $envelope = $serializer->decode($forged);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public function testEncodeListsTheSignedHeaders()
    {
        $serializer = new SigningSerializer(self::createTenantSerializer(), 'secret-key');

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello'), [new BusNameStamp('the_bus')]));

        $this->assertSame(['tenant'], json_decode($encoded['headers']['Sign-Headers'], true));
        $this->assertSame('application/json', $encoded['headers']['Content-Type']);
    }

    public function testEncodeListsTheSignedHeadersWithoutEscapingThem()
    {
        $serializer = new SigningSerializer(self::createTenantSerializer([], ['tenant/id' => 'acme', 'région' => 'eu']), 'secret-key');

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $this->assertSame('["tenant/id","région"]', $encoded['headers']['Sign-Headers']);
        $this->assertEquals(new DummyMessage('hello'), $serializer->decode($encoded)->getMessage());
    }

    public function testEncodeSignsAsBeforeTheSignedHeadersWereListedWhenOnlyTheHeadersThatDescribeTheMessageAreWritten()
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode(new Envelope(new DummyMessage('hello'), [new BusNameStamp('the_bus')]));

        $this->assertArrayNotHasKey('Sign-Headers', $encoded['headers']);
        $this->assertSame('v2:2848ec5ccbd264b23a447faa609df7def2eb2f1ff3fad580f26630025da2c3a0', $encoded['headers']['Body-Sign']);
    }

    #[DataProvider('provideTamperedHeaders')]
    public function testDecodeRejectsATamperedHeaderOfTheInnerSerializer(\Closure $tamper)
    {
        $serializer = new SigningSerializer($inner = self::createTenantSerializer(), 'secret-key');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $envelope = $serializer->decode($tamper($encoded));

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertNull($inner->decodedHeaders);
    }

    public static function provideTamperedHeaders(): iterable
    {
        yield 'changed' => [static function (array $encoded) {
            $encoded['headers']['tenant'] = 'other';

            return $encoded;
        }];
        yield 'removed' => [static function (array $encoded) {
            unset($encoded['headers']['tenant']);

            return $encoded;
        }];
        yield 'removed from the list of signed headers' => [static function (array $encoded) {
            $encoded['headers']['Sign-Headers'] = json_encode(array_values(array_diff(json_decode($encoded['headers']['Sign-Headers'], true), ['tenant'])));

            return $encoded;
        }];
        yield 'nested in the list of signed headers' => [static function (array $encoded) {
            $encoded['headers']['Sign-Headers'] = '[["tenant"]]';

            return $encoded;
        }];
        yield 'without the list of signed headers' => [static function (array $encoded) {
            unset($encoded['headers']['Sign-Headers'], $encoded['headers']['tenant']);

            return $encoded;
        }];
    }

    public function testDecodePassesOnlyTheSignedHeadersToTheInnerSerializer()
    {
        $serializer = new SigningSerializer($inner = self::createTenantSerializer(), 'secret-key');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['x-added'] = 'added on the way';

        $envelope = $serializer->decode($encoded);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
        $this->assertSame(['type' => DummyMessage::class, 'Content-Type' => 'application/json', 'tenant' => 'acme'], $inner->decodedHeaders);
    }

    public function testDecodeVerifiesAMessageWhoseTransportMovedTheContentType()
    {
        $serializer = new SigningSerializer($inner = self::createTenantSerializer(), 'secret-key');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));
        unset($encoded['headers']['Content-Type']);

        $envelope = $serializer->decode($encoded);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
        $this->assertSame(['type' => DummyMessage::class, 'tenant' => 'acme'], $inner->decodedHeaders);
    }

    public function testDecodePassesOnlyTheSignedHeadersOfAMessageSignedBeforeTheSignedHeadersWereListed()
    {
        $serializer = new SigningSerializer($inner = self::createTenantSerializer(), 'secret-key');
        $encoded = [
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"the_bus"}]',
                'Content-Type' => 'application/json',
                'Body-Sign' => 'v2:2848ec5ccbd264b23a447faa609df7def2eb2f1ff3fad580f26630025da2c3a0',
                'Sign-Algo' => 'sha256',
                'tenant' => 'added on the way',
            ],
        ];

        $envelope = $serializer->decode($encoded);

        $this->assertSame('the_bus', $envelope->last(BusNameStamp::class)?->getBusName());
        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
        $this->assertSame(['type' => DummyMessage::class, 'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"the_bus"}]', 'Content-Type' => 'application/json'], $inner->decodedHeaders);
    }

    public function testDecodeFailureOfASignedMessageCarriesOnlyItsSignedHeaders()
    {
        $encoded = (new SigningSerializer(self::createTenantSerializer(['dummy' => DummyMessage::class]), 'secret-key'))->encode(new Envelope(new DummyMessage('hello')));
        $encoded['headers']['x-added'] = 'added on the way';
        $serializer = new SigningSerializer(self::createTenantSerializer(), 'secret-key', 'sha256', true);

        $failed = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failed->getMessage());
        $this->assertArrayNotHasKey('x-added', $failed->getMessage()->encodedEnvelope['headers']);

        $reencoded = $serializer->encode($failed->with(new SentToFailureTransportStamp('async'), new DelayStamp(0), new RedeliveryStamp(0)));

        $this->assertArrayNotHasKey('x-added', $reencoded['headers']);
        $this->assertTrue($serializer->decode($reencoded)->last(TrustStamp::class)?->isTrusted());
    }

    #[DataProvider('provideExceptionsThrownByTheInnerSerializer')]
    public function testDecodeReturnsATrustedUnrecoverableFailureWhenTheInnerSerializerThrowsOnAVerifiedMessage(\Throwable $exception)
    {
        $encoded = (new SigningSerializer(self::createTenantSerializer(), 'secret-key'))->encode(new Envelope(new DummyMessage('hello')));
        $signedEncoded = $encoded;
        $encoded['headers']['x-added'] = 'added on the way';
        $serializer = new SigningSerializer(self::createThrowingSerializer($exception), 'secret-key');

        $envelope = $serializer->decode($encoded);
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame('Cannot fetch the key.', $failure->getMessage());
        $this->assertSame(123, $failure->getCode());
        $this->assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure->getPrevious());
        $this->assertSame($exception, $failure->getPrevious()->getPrevious());
        $this->assertSame($signedEncoded, $failure->encodedEnvelope);
        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
    }

    public static function provideExceptionsThrownByTheInnerSerializer(): iterable
    {
        yield 'decoding failure' => [new MessageDecodingFailedException('Cannot fetch the key.', 123)];
        yield 'other exception' => [new \RuntimeException('Cannot fetch the key.', 123)];
    }

    public function testDecodeReturnsAnUntrustedUnrecoverableFailureWhenTheInnerSerializerThrowsOnAMessageWithABodyOnlySignature()
    {
        $exception = new \RuntimeException('Cannot fetch the key.');
        $encoded = self::signBodyOnly((new Serializer())->encode(new Envelope(new DummyMessage('hello'))));
        $serializer = SigningSerializer::forMessageTypes(self::createThrowingSerializer($exception), 'secret-key', [DummyMessage::class]);

        $envelope = $serializer->decode($encoded);
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertInstanceOf(UnrecoverableMessageHandlingException::class, $failure->getPrevious());
        $this->assertSame($exception, $failure->getPrevious()->getPrevious());
        $this->assertSame($encoded, $failure->encodedEnvelope);
        $this->assertNull($envelope->last(TrustStamp::class));
    }

    #[DataProvider('provideEnumCasesCarriedBySignedMessages')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureWithoutAutoloadingTheEnumsTheBodyCarries(string $search, string $replace)
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $body = str_replace($search, $replace, serialize(new Envelope(new DummyMessage('hello'))));
        $requested = [];
        $autoloader = static function (string $class) use (&$requested) {
            $requested[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $envelope = $serializer->decode(['body' => addslashes($body), 'headers' => []]);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertNotContains('Unknown\Missing\EnumName', $requested);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame(\sprintf('Message "%s" requires a signature but none was found.', DummyMessage::class), $envelope->getMessage()->getPrevious()->getMessage());
    }

    public static function provideEnumCasesCarriedBySignedMessages(): iterable
    {
        $stamps = serialize([DummyStampHoldingAnObject::class => [new DummyStampHoldingAnObject(DummyMessageEnum::A)]]);

        yield 'in the stamps' => ['a:0:{}', str_replace(serialize(DummyMessageEnum::A), 'E:33:"Unknown\Missing\EnumName:CaseName";', $stamps)];
        yield 'in a property of the message' => ['s:5:"hello"', 'E:33:"Unknown\Missing\EnumName:CaseName"'];
    }

    #[DataProvider('provideMessagesThatAStampHoldsToo')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsMissingSignatureOfAMessageThatAStampHoldsToo(string $search, string $replace)
    {
        $message = new DummyMessage('hello');
        $body = str_replace($search, $replace, serialize(new Envelope($message, [new DummyStampHoldingAnObject($message)])));

        $envelope = $this->createSerializer([DummyMessage::class])->decode(['body' => addslashes($body), 'headers' => []]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame(\sprintf('Message "%s" requires a signature but none was found.', DummyMessage::class), $envelope->getMessage()->getPrevious()->getMessage());
    }

    public static function provideMessagesThatAStampHoldsToo(): iterable
    {
        yield 'carrying an enum case whose class is not loaded' => ['s:5:"hello"', 'E:33:"Unknown\Missing\EnumName:CaseName"'];
        yield 'carrying a string that contains "C:"' => ['s:5:"hello"', 's:6:"C:\foo"'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsUnsignedMessageThatAStampHoldsToo()
    {
        $serializer = $this->createSerializer([DummyMessageEnum::class]);
        $message = new DummyMessage('C:\foo');

        $envelope = $serializer->decode($serializer->encode(new Envelope($message, [new DummyStampHoldingAnObject($message)])));

        $this->assertEquals($message, $envelope->getMessage());
    }

    #[DataProvider('provideUnsignedMessagesOfClassesThatDoNotExist')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsUnsignedMessageOfAClassThatDoesNotExist(string $message)
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $body = str_replace('O:8:"stdClass":0:{}', $message, serialize(new Envelope(new \stdClass())));

        $envelope = $serializer->decode(['body' => addslashes($body), 'headers' => []]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public static function provideUnsignedMessagesOfClassesThatDoNotExist(): iterable
    {
        yield 'object' => ['O:25:"Unknown\Missing\ClassName":0:{}'];
        yield 'enum case' => ['E:33:"Unknown\Missing\EnumName:CaseName";'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsUnsignedEnumCaseOfASignedType()
    {
        $serializer = $this->createSerializer([DummyMessageEnum::class]);
        $case = DummyMessageEnum::class.':A';
        $body = str_replace('O:8:"stdClass":0:{}', 'E:'.\strlen($case).':"'.$case.'";', serialize(new Envelope(new \stdClass())));

        $envelope = $serializer->decode(['body' => addslashes($body), 'headers' => []]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame(\sprintf('Message "%s" requires a signature but none was found.', DummyMessageEnum::class), $envelope->getMessage()->getPrevious()->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeFailureOfASignedMessageCarriesTheSignedEnvelope()
    {
        $encoded = $this->createJsonSerializer([DummyMessage::class], ['dummy' => DummyMessage::class])->encode(new Envelope(new DummyMessage('hello'), [new BusNameStamp('the_bus')]));

        $envelope = $this->createJsonSerializer([DummyMessage::class])->decode($encoded);
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($encoded, $failure->encodedEnvelope);
        $this->assertStringStartsWith('Could not decode message: ', $failure->getMessage());
        $this->assertInstanceOf(SerializerExceptionInterface::class, $failure->getPrevious());
        $this->assertSame('the_bus', $envelope->last(BusNameStamp::class)?->getBusName());

        $decoded = $this->createJsonSerializer([DummyMessage::class], ['dummy' => DummyMessage::class])->decode($failure->encodedEnvelope);

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeFailureThrownByTheInnerSerializerCarriesTheSignedEnvelope()
    {
        $inner = new class implements SerializerInterface {
            public function decode(array $encodedEnvelope): Envelope
            {
                throw new MessageDecodingFailedException('Cannot decode.');
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'the-body'];
            }
        };
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $failure = $serializer->decode($encoded)->getMessage();

        $this->assertSame('Cannot decode.', $failure->getMessage());
        $this->assertSame($encoded, $failure->encodedEnvelope);
    }

    public function testDecodeFailureThrownByTheInnerSerializerOfAnUnverifiedMessageIsThrown()
    {
        $inner = new class implements SerializerInterface {
            public function decode(array $encodedEnvelope): Envelope
            {
                throw new MessageDecodingFailedException('Cannot decode.');
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'the-body'];
            }
        };
        $serializer = new SigningSerializer($inner, 'secret-key', 'sha256', true);

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('Cannot decode.');

        $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')])));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsUnsignedIncompleteObjectNamedAfterASignedType()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        // serialize() writes this object back as a DummyMessage
        $message = 'O:22:"__PHP_Incomplete_Class":1:{s:27:"__PHP_Incomplete_Class_Name";'.serialize(DummyMessage::class).'}';
        $body = str_replace('O:8:"stdClass":0:{}', $message, serialize(new Envelope(new \stdClass())));

        $envelope = $serializer->decode(['body' => addslashes($body), 'headers' => []]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame('Could not decode Envelope: The message cannot be an instance of "__PHP_Incomplete_Class".', $envelope->getMessage()->getMessage());
    }

    public function testExceptionThrownByTheInnerSerializerOfAnUnverifiedMessageIsThrownAsADecodingFailure()
    {
        $exception = new \RuntimeException('Cannot fetch the key.', 123);
        $inner = new class($exception) implements SerializerInterface {
            public function __construct(
                private \Throwable $exception,
            ) {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                throw $this->exception;
            }

            public function encode(Envelope $envelope): array
            {
                return ['body' => 'the-body'];
            }
        };
        $serializer = new SigningSerializer($inner, 'secret-key', 'sha256', true);

        try {
            $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')])));
            $this->fail('An exception should have been thrown.');
        } catch (MessageDecodingFailedException $e) {
            $this->assertSame('Cannot fetch the key.', $e->getMessage());
            $this->assertSame(123, $e->getCode());
            $this->assertSame($exception, $e->getPrevious());
        }
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeSignsTheDecodeFailureOfASignedMessage()
    {
        $fixedSerializer = $this->createJsonSerializer([DummyMessage::class], ['dummy' => DummyMessage::class]);
        $serializer = $this->createJsonSerializer([DummyMessage::class]);
        $failed = $serializer->decode($fixedSerializer->encode(new Envelope(new DummyMessage('hello'), [new BusNameStamp('the_bus')])));

        $encoded = $serializer->encode($failed->with(new SentToFailureTransportStamp('async'), new DelayStamp(0), new RedeliveryStamp(0)));

        $failure = $serializer->decode($encoded)->getMessage();
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($encoded, $failure->encodedEnvelope);

        $decoded = $fixedSerializer->decode($encoded);

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
        $this->assertSame('the_bus', $decoded->last(BusNameStamp::class)?->getBusName());
        $this->assertSame('async', $decoded->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        $this->assertSame(0, $decoded->last(RedeliveryStamp::class)?->getRetryCount());
    }

    #[DataProvider('provideUnverifiedMessages')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeDoesNotSignTheDecodeFailureOfAnUnverifiedMessage(array $encodedEnvelope)
    {
        $serializer = $this->createJsonSerializer([DummyMessage::class, \Throwable::class]);
        $failed = $serializer->decode($encodedEnvelope);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failed->getMessage());

        $encoded = $serializer->encode($failed->with(new DelayStamp(1000), new RedeliveryStamp(1)));

        $this->assertArrayNotHasKey('Body-Sign', $encoded['headers']);
        $this->assertArrayNotHasKey('Sign-Algo', $encoded['headers']);

        $envelope = $serializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public static function provideUnverifiedMessages(): iterable
    {
        $forged = ['body' => '{"message":"forged"}', 'headers' => ['type' => DummyMessage::class]];

        yield 'without signature' => [$forged];
        yield 'with an invalid signature' => [['headers' => $forged['headers'] + ['Body-Sign' => 'v2:'.str_repeat('0', 64), 'Sign-Algo' => 'sha256']] + $forged];
        yield 'signed with another key' => [(new SigningSerializer(new Serializer(), 'another-key', [DummyMessage::class]))->encode(new Envelope(new DummyMessage('forged')))];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeDoesNotSignADecodeFailureWhenNoMessageTypeRequiresSignature()
    {
        $signed = $this->createJsonSerializer([DummyMessage::class])->encode(new Envelope(new DummyMessage('hello')));
        $failure = new Envelope(new MessageDecodingFailedException('Cannot decode.', 0, null, $signed), [new BusNameStamp('other_bus')]);

        $encoded = $this->createJsonSerializer([])->encode($failure);

        $envelope = $this->createJsonSerializer([DummyMessage::class])->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRejectsAnUnsignedDecodeFailureThatCarriesASignedEnvelope()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $wrapper = (new PhpSerializer())->encode(new Envelope(new MessageDecodingFailedException('Cannot decode.', 0, null, $serializer->encode(new Envelope(new DummyMessage('hello')))), [new BusNameStamp('other_bus')]));

        $envelope = $serializer->decode($wrapper);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame($wrapper, $envelope->getMessage()->encodedEnvelope);
        $this->assertNull($envelope->last(BusNameStamp::class));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeFailureOfASignedMessageCanBeReplayedWithPhpSerializer()
    {
        $serializer = $this->createSerializer([DummyMessage::class]);
        $encoded = $this->sign(['body' => addslashes(str_replace('s:5:"hello";', 'O:25:"Unknown\Missing\ClassName":0:{}', serialize(new Envelope(new DummyMessage('hello')))))]);

        $failed = $serializer->decode($encoded);

        $this->assertSame($encoded, $failed->getMessage()->encodedEnvelope);

        $envelope = $serializer->decode($serializer->encode($failed->with(new DelayStamp(1000), new RedeliveryStamp(1))));
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($encoded, $failure->encodedEnvelope);
        $this->assertSame(1, $envelope->last(RedeliveryStamp::class)?->getRetryCount());

        $replayed = $serializer->decode($failure->encodedEnvelope)->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $replayed);
        $this->assertSame('Could not decode Envelope: Message class "Unknown\Missing\ClassName" not found during decoding.', $replayed->getMessage());
    }

    public function testSignAllSignsEveryMessage()
    {
        $serializer = $this->createSignAllSerializer(new Serializer());

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
        $this->assertSame('sha256', $encoded['headers']['Sign-Algo']);

        $decoded = $serializer->decode($encoded);

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
        $this->assertTrue($decoded->last(TrustStamp::class)?->isTrusted());
    }

    #[DataProvider('provideMessagesRefusedByATransportThatSignsEverything')]
    public function testSignAllRefusesAMessageWithoutReadingIt(array $encodedEnvelope, string $expectedError)
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public array $calls = [];

            public function getMessageType(array $encodedEnvelope): ?string
            {
                $this->calls[] = __FUNCTION__;

                return $encodedEnvelope['headers']['type'] ?? null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->calls[] = __FUNCTION__;

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                throw new \BadMethodCallException();
            }
        };
        $serializer = $this->createSignAllSerializer($inner);
        $requested = [];
        $autoloader = static function (string $class) use (&$requested) {
            $requested[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $envelope = $serializer->decode($encodedEnvelope);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertSame([], preg_grep('/^Unknown\\\\/', $requested));
        $this->assertSame([], $inner->calls);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame($expectedError, $envelope->getMessage()->getMessage());
        $this->assertSame($encodedEnvelope, $envelope->getMessage()->encodedEnvelope);
        $this->assertSame([], $envelope->all());
    }

    public static function provideMessagesRefusedByATransportThatSignsEverything(): iterable
    {
        $message = [
            'body' => '{"message":"forged"}',
            'headers' => [
                'type' => 'Unknown\Missing\MessageClass',
                'X-Message-Stamp-Unknown\Missing\StampClass' => '[{}]',
                'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"the_bus"}]',
            ],
        ];
        $signed = self::signWith($message, 'secret-key');
        $signedWithAnotherKey = self::signWith($message, 'another-key');

        yield 'without signature' => [$message, 'The message requires a signature but none was found.'];
        yield 'with a signature that is not a string' => [['headers' => ['Body-Sign' => [$signed['headers']['Body-Sign']]] + $message['headers']] + $message, 'The message requires a signature but none was found.'];
        yield 'signed with another key' => [$signedWithAnotherKey, 'Invalid message signature.'];
        yield 'with a tampered type' => [['headers' => ['type' => 'Unknown\Missing\OtherClass'] + $signed['headers']] + $signed, 'Invalid message signature.'];
        yield 'with a body-only signature' => [['headers' => ['Body-Sign' => hash_hmac('sha256', $message['body'], 'secret-key'), 'Sign-Algo' => 'sha256'] + $message['headers']] + $message, 'The signature of the message does not cover its headers.'];
        yield 'with another algorithm' => [['headers' => ['Sign-Algo' => 'md5'] + $signedWithAnotherKey['headers']] + $signedWithAnotherKey, 'Expected "sha256" signature algorithm, "md5" given.'];
        yield 'with an algorithm that is not a string' => [['headers' => ['Sign-Algo' => ['md5']] + $signedWithAnotherKey['headers']] + $signedWithAnotherKey, 'Invalid message signature.'];
        yield 'signed as unverified' => [self::signWith($message, 'secret-key', false), 'The message is signed as unverified: only a failure transport accepts it.'];
    }

    public function testSignAllRefusesAnUnsignedDecodeFailureThatCarriesASignedEnvelope()
    {
        $serializer = $this->createSignAllSerializer(new PhpSerializer());
        $wrapper = (new PhpSerializer())->encode(new Envelope(new MessageDecodingFailedException('Cannot decode.', 0, null, $serializer->encode(new Envelope(new DummyMessage('hello')))), [new BusNameStamp('other_bus')]));

        $envelope = $serializer->decode($wrapper);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame($wrapper, $envelope->getMessage()->encodedEnvelope);
        $this->assertSame([], $envelope->all());
    }

    #[DataProvider('provideEnvelopesSignedAsUnverifiedUnlessTrusted')]
    public function testSignAllSignsEveryEnvelopeAndMarksTheOnesItDidNotVerify(\Closure $createEnvelope, bool $expectVerified)
    {
        $serializer = $this->createSignAllSerializer(new Serializer());

        $encoded = $serializer->encode($createEnvelope($serializer));

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
        $this->assertSame('sha256', $encoded['headers']['Sign-Algo']);
        $this->assertSame($expectVerified ? null : 'unverified', $encoded['headers']['Sign-Trust'] ?? null);
    }

    public static function provideEnvelopesSignedAsUnverifiedUnlessTrusted(): iterable
    {
        yield 'dispatched in process' => [static fn (): Envelope => new Envelope(new DummyMessage('hello')), true];
        yield 'verified on receipt' => [static fn (SerializerInterface $serializer): Envelope => $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'))))->with(new ReceivedStamp('async')), true];
        yield 'verified on receipt, then redispatched' => [static fn (SerializerInterface $serializer): Envelope => $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello')))), true];
        yield 'received without verification' => [static fn (): Envelope => (new Serializer())->decode((new Serializer())->encode(new Envelope(new DummyMessage('hello'))))->with(new ReceivedStamp('async')), false];
        yield 'redispatched without verification' => [static fn (): Envelope => new Envelope(new DummyMessage('hello'), [TrustStamp::untrusted()]), false];
        yield 'received with a forged trust stamp' => [static fn (SerializerInterface $serializer): Envelope => new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async'), unserialize(serialize($serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'))))->last(TrustStamp::class)))]), false];
        yield 'received signed as unverified by a failure transport' => [static fn (): Envelope => self::createSignAllFailureSerializer()->decode(self::signWith((new Serializer())->encode(new Envelope(new DummyMessage('hello'))), 'secret-key', false))->with(new ReceivedStamp('failed')), false];
        yield 'created in process and received from a transport that trusts it' => [static fn (): Envelope => new Envelope(new DummyMessage('hello'), [new ReceivedStamp('scheduler_default'), TrustStamp::trusted()]), true];
        yield 'received from a transport that redispatches it without trusting it' => [static fn (): Envelope => new Envelope(new DummyMessage('hello'), [new ReceivedStamp('scheduler_default'), new RedispatchStamp()]), false];
        yield 'redispatched after a failed verification' => [static fn (): Envelope => new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async'), TrustStamp::untrusted(), new RedispatchStamp()]), false];
    }

    #[DataProvider('provideEnvelopesVerifiedPerMessageTypeSignedAsUnverifiedUnlessTheSignatureCoveredTheHeaders')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignAllSignsTheEnvelopesVerifiedPerMessageTypeAsUnverifiedUnlessTheSignatureCoveredTheHeaders(\Closure $createEnvelope, bool $expectVerified)
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode($createEnvelope());

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
        $this->assertSame($expectVerified ? null : 'unverified', $encoded['headers']['Sign-Trust'] ?? null);
    }

    public static function provideEnvelopesVerifiedPerMessageTypeSignedAsUnverifiedUnlessTheSignatureCoveredTheHeaders(): iterable
    {
        yield 'verified by a transport that signs per message type' => [static fn (): Envelope => (new SigningSerializer(new Serializer(), 'secret-key', [DummyMessage::class]))->decode((new SigningSerializer(new Serializer(), 'secret-key', [DummyMessage::class]))->encode(new Envelope(new DummyMessage('hello'))))->with(new ReceivedStamp('async')), true];
        yield 'received with a body-only signature' => [static fn (): Envelope => (new SigningSerializer(new Serializer(), 'secret-key', [DummyMessage::class]))->decode(self::signBodyOnly((new Serializer())->encode(new Envelope(new DummyMessage('hello')))))->with(new ReceivedStamp('async')), false];
    }

    #[DataProvider('provideDecodeFailuresSignedAsUnverifiedUnlessTheirEnvelopeWasVerified')]
    public function testSignAllSignsEveryDecodeFailureAndMarksTheOnesWhoseEnvelopeItDidNotVerify(array $carriedEnvelope, bool $expectVerified)
    {
        $serializer = $this->createSignAllSerializer(new Serializer());

        $encoded = $serializer->encode(new Envelope(new MessageDecodingFailedException('Cannot decode.', 0, null, $carriedEnvelope)));

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
        $this->assertSame($expectVerified ? null : 'unverified', $encoded['headers']['Sign-Trust'] ?? null);
    }

    public static function provideDecodeFailuresSignedAsUnverifiedUnlessTheirEnvelopeWasVerified(): iterable
    {
        $encoded = (new Serializer())->encode(new Envelope(new DummyMessage('hello')));

        yield 'signed' => [self::signWith($encoded, 'secret-key'), true];
        yield 'unsigned' => [$encoded, false];
        yield 'signed with another key' => [self::signWith($encoded, 'another-key'), false];
        yield 'with a body-only signature' => [self::signBodyOnly($encoded), false];
        yield 'signed as unverified' => [self::signWith($encoded, 'secret-key', false), false];
    }

    #[DataProvider('provideMessagesRefusedBySignature')]
    public function testDecodeFailureOfAMessageRefusedForItsSignatureIsNeverSigned(SerializerInterface $serializer, array $encodedEnvelope)
    {
        $this->assertDecodeFailureOfAMessageRefusedForItsSignatureIsNeverSigned($serializer, $encodedEnvelope);
    }

    #[DataProvider('provideMessagesRefusedBySignaturePerMessageType')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeFailureOfAMessageRefusedForItsSignaturePerMessageTypeIsNeverSigned(\Closure $createSerializer, array $encodedEnvelope)
    {
        $this->assertDecodeFailureOfAMessageRefusedForItsSignatureIsNeverSigned($createSerializer(), $encodedEnvelope);
    }

    private function assertDecodeFailureOfAMessageRefusedForItsSignatureIsNeverSigned(SerializerInterface $serializer, array $encodedEnvelope): void
    {
        $refused = $serializer->decode($encodedEnvelope);
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $refused->getMessage()->getPrevious());

        $failureSerializer = self::createSignAllFailureSerializer();
        $encoded = $failureSerializer->encode($refused->with(new SentToFailureTransportStamp('async'), new DelayStamp(0), new RedeliveryStamp(0)));

        $this->assertArrayNotHasKey('Body-Sign', $encoded['headers'] ?? []);
        $this->assertArrayNotHasKey('Sign-Algo', $encoded['headers'] ?? []);
        $this->assertArrayNotHasKey('Sign-Trust', $encoded['headers'] ?? []);

        $envelope = $failureSerializer->decode($encoded);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public static function provideMessagesRefusedBySignature(): iterable
    {
        foreach (['JSON' => new Serializer(), 'PHP' => new PhpSerializer()] as $format => $inner) {
            $encoded = $inner->encode(new Envelope(new DummyMessage('hello')));

            yield $format.', unsigned, by a transport that signs every message' => [new SigningSerializer($inner, 'secret-key'), $encoded];
            yield $format.', signed as unverified, by a transport that signs every message' => [new SigningSerializer($inner, 'secret-key'), self::signWith($encoded, 'secret-key', false)];
        }
    }

    public static function provideMessagesRefusedBySignaturePerMessageType(): iterable
    {
        foreach (['JSON' => new Serializer(), 'PHP' => new PhpSerializer()] as $format => $inner) {
            $encoded = $inner->encode(new Envelope(new DummyMessage('hello')));
            $createSerializer = static fn (): SigningSerializer => new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

            yield $format.', unsigned' => [$createSerializer, $encoded];
            yield $format.', signed as unverified' => [$createSerializer, self::signWith($encoded, 'secret-key', false)];
        }
    }

    public function testSignAllFailureTransportAcceptsAMessageSignedAsUnverified()
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')]));

        $envelope = self::createSignAllFailureSerializer()->decode($encoded);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertNotNull($trust = $envelope->last(TrustStamp::class));
        $this->assertFalse($trust->isTrusted());
    }

    public function testSignAllFailureTransportAcceptsAVerifiedMessageAsVerified()
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode(new Envelope(new DummyMessage('hello')));

        $this->assertTrue(self::createSignAllFailureSerializer()->decode($encoded)->last(TrustStamp::class)?->isTrusted());
    }

    public function testSignAllFailureTransportAcceptsAMessageSignedAsUnverifiedWithoutReadingItsType()
    {
        $inner = new class implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public array $calls = [];

            public function getMessageType(array $encodedEnvelope): ?string
            {
                $this->calls[] = __FUNCTION__;

                return $encodedEnvelope['headers']['type'] ?? null;
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->calls[] = __FUNCTION__;

                return new Envelope(new DummyMessage('hello'));
            }

            public function encode(Envelope $envelope): array
            {
                throw new \BadMethodCallException();
            }
        };
        $encoded = self::signWith((new Serializer())->encode(new Envelope(new DummyMessage('hello'))), 'secret-key', false);

        $envelope = (new SigningSerializer($inner, 'secret-key', 'sha256', true))->decode($encoded);

        $this->assertSame(['decode'], $inner->calls);
        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertNotNull($trust = $envelope->last(TrustStamp::class));
        $this->assertFalse($trust->isTrusted());
    }

    public function testAddingOrRemovingTheUnverifiedMarkInvalidatesTheSignature()
    {
        $this->assertUnverifiedMarkIsCoveredByTheSignature(self::createSignAllFailureSerializer());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testAddingOrRemovingTheUnverifiedMarkInvalidatesTheSignatureOfAMessageType()
    {
        $this->assertUnverifiedMarkIsCoveredByTheSignature($this->createJsonSerializer([DummyMessage::class]));
    }

    private function assertUnverifiedMarkIsCoveredByTheSignature(SerializerInterface $serializer): void
    {
        $verified = $serializer->encode(new Envelope(new DummyMessage('hello')));
        $unverified = $serializer->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')]));

        $this->assertArrayNotHasKey('Sign-Trust', $verified['headers']);
        $this->assertSame('unverified', $unverified['headers']['Sign-Trust']);
        $this->assertTrue($serializer->decode($verified)->last(TrustStamp::class)?->isTrusted());

        $marked = $verified;
        $marked['headers']['Sign-Trust'] = 'unverified';
        $unmarked = $unverified;
        unset($unmarked['headers']['Sign-Trust']);
        $remarked = $unverified;
        $remarked['headers']['Sign-Trust'] = 'verified';

        foreach ([$marked, $unmarked, $remarked] as $tampered) {
            $envelope = $serializer->decode($tampered);

            $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
            $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        }
    }

    public function testMessageSignedBeforeTheUnverifiedMarkExistedCountsAsVerified()
    {
        foreach ([$this->createSignAllSerializer(new Serializer()), self::createSignAllFailureSerializer()] as $serializer) {
            $this->assertMessageSignedBeforeTheUnverifiedMarkExistedCountsAsVerified($serializer);
        }
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testMessageSignedBeforeTheUnverifiedMarkExistedCountsAsVerifiedForAMessageType()
    {
        $this->assertMessageSignedBeforeTheUnverifiedMarkExistedCountsAsVerified($this->createJsonSerializer([DummyMessage::class]));
    }

    private function assertMessageSignedBeforeTheUnverifiedMarkExistedCountsAsVerified(SerializerInterface $serializer): void
    {
        $envelope = $serializer->decode([
            'body' => '{"message":"hello"}',
            'headers' => [
                'type' => DummyMessage::class,
                'X-Message-Stamp-'.BusNameStamp::class => '[{"busName":"the_bus"}]',
                'Content-Type' => 'application/json',
                'Body-Sign' => 'v2:2848ec5ccbd264b23a447faa609df7def2eb2f1ff3fad580f26630025da2c3a0',
                'Sign-Algo' => 'sha256',
            ],
        ]);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertSame('the_bus', $envelope->last(BusNameStamp::class)?->getBusName());
        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
    }

    #[DataProvider('provideEnvelopesOfASignedTypeSignedAsUnverifiedUnlessTrusted')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeMarksAMessageOfASignedTypeAsUnverifiedUnlessTrusted(Envelope $envelope, bool $expectVerified)
    {
        $encoded = $this->createJsonSerializer([DummyMessage::class])->encode($envelope);

        $this->assertStringStartsWith('v2:', $encoded['headers']['Body-Sign']);
        $this->assertSame($expectVerified ? null : 'unverified', $encoded['headers']['Sign-Trust'] ?? null);
    }

    public static function provideEnvelopesOfASignedTypeSignedAsUnverifiedUnlessTrusted(): iterable
    {
        yield 'dispatched in process' => [new Envelope(new DummyMessage('hello')), true];
        yield 'verified on receipt' => [new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async'), TrustStamp::trusted()]), true];
        yield 'received without verification' => [new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')]), false];
        yield 'redispatched without verification' => [new Envelope(new DummyMessage('hello'), [TrustStamp::untrusted()]), false];
        yield 'created in process and received from a transport that trusts it' => [new Envelope(new DummyMessage('hello'), [new ReceivedStamp('scheduler_default'), TrustStamp::trusted()]), true];
        yield 'received from a transport that redispatches it without trusting it' => [new Envelope(new DummyMessage('hello'), [new ReceivedStamp('scheduler_default'), new RedispatchStamp()]), false];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEncodeDoesNotSignAMessageOfAnUnsignedTypeEvenWhenUnverified()
    {
        $encoded = $this->createJsonSerializer([DummyMessage::class])->encode(new Envelope(new DummyMessageWithSerializedTypeName('hello'), [new ReceivedStamp('async'), TrustStamp::untrusted()]));

        $this->assertArrayNotHasKey('Body-Sign', $encoded['headers']);
        $this->assertArrayNotHasKey('Sign-Trust', $encoded['headers']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeRefusesAMessageSignedAsUnverifiedWhoseTypeRequiresASignature()
    {
        $serializer = $this->createJsonSerializer([DummyMessage::class]);

        $envelope = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')])));

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
        $this->assertSame(\sprintf('Message "%s" requires a verified signature, but it is signed as unverified.', DummyMessage::class), $envelope->getMessage()->getMessage());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsAMessageSignedAsUnverifiedWhoseTypeDoesNotRequireASignature()
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode(new Envelope(new DummyMessage('hello'), [new ReceivedStamp('async')]));

        $envelope = $this->createJsonSerializer([ChildDummyMessage::class])->decode($encoded);

        $this->assertSame('hello', $envelope->getMessage()->getMessage());
        $this->assertNotNull($trust = $envelope->last(TrustStamp::class));
        $this->assertFalse($trust->isTrusted());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeMarksOnlyASignatureThatCoversTheHeadersAsVerified()
    {
        $inner = new Serializer();
        $serializer = new SigningSerializer($inner, 'secret-key', [DummyMessage::class]);

        $this->assertTrue($serializer->decode($serializer->encode(new Envelope(new DummyMessage('hello'))))->last(TrustStamp::class)?->isTrusted());
        $this->assertNull($serializer->decode(self::signBodyOnly($inner->encode(new Envelope(new DummyMessage('hello')))))->last(TrustStamp::class));
    }

    public function testEncodeSignsWithTheFirstOfSeveralKeys()
    {
        $envelope = new Envelope(new DummyMessage('hello'));

        $encoded = (new SigningSerializer(new Serializer(), ['new-key', 'old-key']))->encode($envelope);

        $this->assertSame((new SigningSerializer(new Serializer(), 'new-key'))->encode($envelope), $encoded);
    }

    public function testDecodeAcceptsASignatureFromAnyOfSeveralKeys()
    {
        $serializer = new SigningSerializer(new Serializer(), ['new-key', 'old-key']);

        $decoded = $serializer->decode((new SigningSerializer(new Serializer(), 'old-key'))->encode(new Envelope(new DummyMessage('hello'))));
        $this->assertSame('hello', $decoded->getMessage()->getMessage());

        $envelope = $serializer->decode((new SigningSerializer(new Serializer(), 'other-key'))->encode(new Envelope(new DummyMessage('hello'))));
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertInstanceOf(InvalidMessageSignatureException::class, $envelope->getMessage()->getPrevious());
    }

    public function testSignAllAcceptsASignatureFromAnyOfSeveralKeys()
    {
        $encoded = self::signWith((new Serializer())->encode(new Envelope(new DummyMessage('hello'))), 'old-key');

        $decoded = (new SigningSerializer(new Serializer(), ['new-key', 'old-key']))->decode($encoded);

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
        $this->assertTrue($decoded->last(TrustStamp::class)?->isTrusted());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDecodeAcceptsABodyOnlySignatureFromAnyOfSeveralKeys()
    {
        $inner = new Serializer();
        $serializer = new SigningSerializer($inner, ['new-key', 'secret-key'], [DummyMessage::class]);

        $decoded = $serializer->decode(self::signBodyOnly($inner->encode(new Envelope(new DummyMessage('hello')))));

        $this->assertSame('hello', $decoded->getMessage()->getMessage());
    }

    public function testEncodeSignsWithTheFirstKeyTheDecodeFailureOfAMessageSignedWithAnotherKey()
    {
        $typeToClassMap = ['dummy' => DummyMessage::class];
        $serializer = new SigningSerializer(new Serializer(), ['new-key', 'old-key']);
        $failed = $serializer->decode((new SigningSerializer(new Serializer(null, 'json', [], $typeToClassMap), 'old-key'))->encode(new Envelope(new DummyMessage('hello'))));
        $this->assertInstanceOf(MessageDecodingFailedException::class, $failed->getMessage());

        $encoded = $serializer->encode($failed->with(new DelayStamp(0), new RedeliveryStamp(0)));

        $decoded = (new SigningSerializer(new Serializer(null, 'json', [], $typeToClassMap), 'new-key'))->decode($encoded);
        $this->assertSame('hello', $decoded->getMessage()->getMessage());
    }

    public function testConstructorRejectsAnEmptyListOfKeys()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('At least one signing key is required.');

        new SigningSerializer(new PhpSerializer(), []);
    }

    #[DataProvider('provideEmptyKeys')]
    public function testConstructorRejectsEmptyKeys(string|array $signingKey)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty signing key is required.');

        new SigningSerializer(new PhpSerializer(), $signingKey);
    }

    public static function provideEmptyKeys(): iterable
    {
        yield 'empty string' => [''];
        yield 'empty string in a list' => [['secret-key', '']];
    }

    public function testEncodeRejectsAnEmptyLazyKey()
    {
        $serializer = new SigningSerializer(new PhpSerializer(), self::createEmptyLazyKey());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty signing key is required.');

        $serializer->encode(new Envelope(new DummyMessage('hello')));
    }

    public function testDecodeRejectsAMessageSignedWithAnEmptyLazyKey()
    {
        $encoded = (new PhpSerializer())->encode(new Envelope(new DummyMessage('forged')));
        $encoded['headers'] = ['Body-Sign' => 'v2:'.hash_hmac('sha256', serialize([$encoded['body'], []]), hash_hmac('sha256', 'v2:', ''))];
        $serializer = new SigningSerializer(new PhpSerializer(), ['secret-key', self::createEmptyLazyKey()]);

        $this->expectException(MessageDecodingFailedException::class);
        $this->expectExceptionMessage('A non-empty signing key is required.');

        $serializer->decode($encoded);
    }

    public function testConstructorTakesTheAlgorithmAsThirdArgument()
    {
        $serializer = new SigningSerializer(new Serializer(), 'secret-key', 'sha512');

        $encoded = $serializer->encode(new Envelope(new DummyMessage('hello')));

        $this->assertSame('sha512', $encoded['headers']['Sign-Algo']);
        $this->assertMatchesRegularExpression('/^v2:[0-9a-f]{128}$/', $encoded['headers']['Body-Sign']);
        $this->assertTrue($serializer->decode($encoded)->last(TrustStamp::class)?->isTrusted());
    }

    public function testConstructorRejectsANonBooleanFourthArgument()
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage(\sprintf('Argument 4 passed to "%s::__construct()" must be of type bool, string given.', SigningSerializer::class));

        new SigningSerializer(new Serializer(), 'secret-key', 'sha256', 'sha512');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testPassingMessageTypesIsDeprecated()
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: Passing a list of message types to "%s::__construct()" is deprecated, pass the algorithm instead to sign every message.', SigningSerializer::class));

        $serializer = new SigningSerializer(new Serializer(), 'secret-key', [DummyMessage::class], 'sha512');

        $this->assertSame('sha512', $serializer->encode(new Envelope(new DummyMessage('hello')))['headers']['Sign-Algo']);
        $this->assertArrayNotHasKey('Body-Sign', $serializer->encode(new Envelope(new DummyMessageWithSerializedTypeName('hello')))['headers']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSigningAMessageBecauseOfItsTypeIsDeprecated()
    {
        $serializer = SigningSerializer::forMessageTypes(new Serializer(), 'secret-key', [DummyMessage::class]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: Signing only the messages that require a signature, such as "%s", is deprecated. Set the "sign" option of their transport to sign every message. In 9.0, their handlers will refuse the messages of transports that do not sign every message.', ChildDummyMessage::class));

        $serializer->encode(new Envelope(new ChildDummyMessage('hello')));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testVerifyingAMessageSignedBecauseOfItsTypeIsDeprecated()
    {
        $encoded = $this->createSignAllSerializer(new Serializer())->encode(new Envelope(new ChildDummyMessage('hello')));

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: Signing only the messages that require a signature, such as "%s", is deprecated. Set the "sign" option of their transport to sign every message. In 9.0, their handlers will refuse the messages of transports that do not sign every message.', ChildDummyMessage::class));

        $envelope = SigningSerializer::forMessageTypes(new Serializer(), 'secret-key', [DummyMessage::class])->decode($encoded);

        $this->assertTrue($envelope->last(TrustStamp::class)?->isTrusted());
    }

    private function createSerializer(array $signedTypes): SerializerInterface
    {
        return new SigningSerializer(new PhpSerializer(), 'secret-key', $signedTypes);
    }

    private function createSignAllSerializer(SerializerInterface $inner): SerializerInterface
    {
        return new SigningSerializer($inner, 'secret-key');
    }

    private static function createSignAllFailureSerializer(): SerializerInterface
    {
        return new SigningSerializer(new Serializer(), 'secret-key', 'sha256', true);
    }

    private function createJsonSerializer(array $signedTypes, array $typeToClassMap = []): SerializerInterface
    {
        return new SigningSerializer(new Serializer(null, 'json', [], $typeToClassMap), 'secret-key', $signedTypes);
    }

    private function sign(array $encoded): array
    {
        $inner = new class($encoded) implements SerializerInterface {
            public function __construct(
                private array $encoded,
            ) {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                throw new \BadMethodCallException();
            }

            public function encode(Envelope $envelope): array
            {
                return $this->encoded;
            }
        };

        return (new SigningSerializer($inner, 'secret-key', [DummyMessage::class]))->encode(new Envelope(new DummyMessage('hello')));
    }

    private static function signWith(array $encoded, string $signingKey, bool $verified = true): array
    {
        $inner = new class($encoded) implements SerializerInterface {
            public function __construct(
                private array $encoded,
            ) {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                throw new \BadMethodCallException();
            }

            public function encode(Envelope $envelope): array
            {
                return $this->encoded;
            }
        };

        return (new SigningSerializer($inner, $signingKey))->encode(new Envelope(new DummyMessage('hello'), $verified ? [] : [new ReceivedStamp('async')]));
    }

    private static function createTenantSerializer(array $typeToClassMap = [], array $headers = ['tenant' => 'acme']): SerializerInterface
    {
        return new class($typeToClassMap, $headers) implements SerializerInterface, MessageTypeAwareSerializerInterface {
            public ?array $decodedHeaders = null;
            private Serializer $serializer;

            public function __construct(
                array $typeToClassMap,
                private array $headers,
            ) {
                $this->serializer = new Serializer(null, 'json', [], $typeToClassMap);
            }

            public function getMessageType(array $encodedEnvelope): ?string
            {
                return $this->serializer->getMessageType($encodedEnvelope, false);
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                $this->decodedHeaders = $encodedEnvelope['headers'] ?? [];

                return $this->serializer->decode($encodedEnvelope);
            }

            public function encode(Envelope $envelope): array
            {
                $encoded = $this->serializer->encode($envelope);
                $encoded['headers'] += $this->headers;

                return $encoded;
            }
        };
    }

    private static function createThrowingSerializer(\Throwable $exception): SerializerInterface
    {
        return new class($exception) implements SerializerInterface {
            public function __construct(
                private \Throwable $exception,
            ) {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                throw $this->exception;
            }

            public function encode(Envelope $envelope): array
            {
                throw new \BadMethodCallException();
            }
        };
    }

    private static function signBodyOnly(array $encoded): array
    {
        $encoded['headers']['Body-Sign'] = hash_hmac('sha256', $encoded['body'] ?? '', 'secret-key');
        $encoded['headers']['Sign-Algo'] = 'sha256';

        return $encoded;
    }

    private static function createEmptyLazyKey(): \Stringable
    {
        return new class implements \Stringable {
            public function __toString(): string
            {
                return '';
            }
        };
    }
}
