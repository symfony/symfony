<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Tests\Messenger;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\KeyManagement\Envelope as EncryptedEnvelope;
use Symfony\Component\KeyManagement\EnvelopeEncrypter;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Messenger\EncryptingSerializer;
use Symfony\Component\KeyManagement\StoredEnvelopeEncrypter;
use Symfony\Component\KeyManagement\Test\InMemoryDataKeyStore;
use Symfony\Component\KeyManagement\Test\InMemoryKms;
use Symfony\Component\KeyManagement\Test\SwitchableKms;
use Symfony\Component\KeyManagement\Tests\Fixtures\Messenger\DummyMessage;
use Symfony\Component\KeyManagement\Tests\Fixtures\Messenger\FailingSerializer;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;

#[RequiresPhpExtension('openssl')]
class EncryptingSerializerTest extends TestCase
{
    public static function provideInnerSerializers(): iterable
    {
        yield 'PhpSerializer' => [new PhpSerializer()];
        yield 'Serializer' => [Serializer::create()];
    }

    public static function provideSerializerChains(): iterable
    {
        yield 'PhpSerializer' => [new PhpSerializer(), false];
        yield 'Serializer' => [Serializer::create(), false];
        yield 'PhpSerializer, signed' => [new PhpSerializer(), true];
        yield 'Serializer, signed' => [Serializer::create(), true];
    }

    #[DataProvider('provideInnerSerializers')]
    public function testEncodedEnvelopeHoldsNoPlaintext(SerializerInterface $inner)
    {
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');

        $encoded = $serializer->encode(self::createFailedEnvelope());

        $this->assertSame(['X-Symfony-Key-Management-Bus' => 'command.bus', 'X-Symfony-Key-Management-Retry-Count' => '1'], $encoded['headers']);
        foreach (['4242 4242', 'alice@example.com', DummyMessage::class, ErrorDetailsStamp::class] as $plaintext) {
            $this->assertStringNotContainsString($plaintext, base64_decode($encoded['body'], true));
        }
    }

    public function testEncodesNoHeaderForAMessageWithoutBusNorRetry()
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');

        $this->assertSame([], $serializer->encode(new Envelope(new DummyMessage('4242 4242')))['headers']);
    }

    #[DataProvider('provideInnerSerializers')]
    public function testRoundTrip(SerializerInterface $inner)
    {
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $envelope = self::createFailedEnvelope();

        $decoded = $serializer->decode($serializer->encode($envelope));

        $this->assertEquals($envelope->getMessage(), $decoded->getMessage());
        $this->assertEquals($envelope->all(BusNameStamp::class), $decoded->all(BusNameStamp::class));
        $this->assertEquals($envelope->all(ErrorDetailsStamp::class), $decoded->all(ErrorDetailsStamp::class));
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($decoded));
    }

    public function testDecodesTheBodyAlone()
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus')]));

        $decoded = $serializer->decode(['body' => $encoded['body']]);

        $this->assertEquals(new DummyMessage('4242 4242'), $decoded->getMessage());
        $this->assertEquals([new BusNameStamp('command.bus')], $decoded->all(BusNameStamp::class));
    }

    public function testEncryptsUnderTheDataKeyOfTheScope()
    {
        $store = new InMemoryDataKeyStore();
        $serializer = new EncryptingSerializer(new PhpSerializer(), new StoredEnvelopeEncrypter($store), 'messenger');

        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242')));

        $this->assertSame($store->current('messenger')->reference, EncryptedEnvelope::fromBytes(base64_decode($encoded['body'], true))->reference);
        $this->assertEquals(new DummyMessage('4242 4242'), $serializer->decode($encoded)->getMessage());
    }

    public function testTransportMetadataIsForwardedToTheInnerSerializer()
    {
        $inner = $this->createMock(SerializerInterface::class);
        $inner->method('encode')->willReturn((new PhpSerializer())->encode(new Envelope(new DummyMessage('4242 4242'))));
        $inner->expects($this->once())->method('decode')
            ->with($this->callback(static fn (array $encodedEnvelope): bool => ['routing_key' => 'urgent'] === $encodedEnvelope['extra']))
            ->willReturn(new Envelope(new DummyMessage('4242 4242')));
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242')));
        $encoded['extra'] = ['routing_key' => 'urgent'];

        $serializer->decode($encoded);
    }

    public function testTamperedEnvelopeProducesDecodingFailure()
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242')));
        $bytes = base64_decode($encoded['body'], true);
        $encoded['body'] = base64_encode(substr($bytes, 0, -1).(substr($bytes, -1) ^ "\x01"));

        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame($encoded, $decoded->getMessage()->encodedEnvelope);
        $this->assertInstanceOf(DecryptionFailedException::class, $decoded->getMessage()->getPrevious());
    }

    public function testEnvelopeEncryptedUnderAnotherKeyProducesDecodingFailure()
    {
        $envelopes = new EnvelopeEncrypter(new InMemoryKms());
        $encoded = (new EncryptingSerializer(new PhpSerializer(), $envelopes, 'orders'))->encode(new Envelope(new DummyMessage('4242 4242')));

        $decoded = (new EncryptingSerializer(new PhpSerializer(), $envelopes, 'payments'))->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertInstanceOf(DecryptionFailedException::class, $decoded->getMessage()->getPrevious());
    }

    public function testValueEncryptedForAnotherUseProducesDecodingFailure()
    {
        $envelopes = new EnvelopeEncrypter(new InMemoryKms());
        $serializer = new EncryptingSerializer(new PhpSerializer(), $envelopes, 'messenger');
        $plaintext = serialize(['body' => (new PhpSerializer())->encode(new Envelope(new DummyMessage('4242 4242')))['body'], 'headers' => [], 'failure' => null]);

        $decoded = $serializer->decode(['body' => base64_encode($envelopes->encrypt('messenger', $plaintext)), 'headers' => []]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertInstanceOf(DecryptionFailedException::class, $decoded->getMessage()->getPrevious());
    }

    #[DataProvider('provideInnerSerializers')]
    public function testEnvelopeThatIsNotEncryptedProducesDecodingFailure(SerializerInterface $inner)
    {
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');

        $decoded = $serializer->decode($inner->encode(new Envelope(new DummyMessage('4242 4242'))));

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertInstanceOf(InvalidArgumentException::class, $decoded->getMessage()->getPrevious());
        $this->assertSame('The body is not an encrypted envelope.', $decoded->getMessage()->getPrevious()->getMessage());
    }

    public static function provideMalformedPlaintexts(): iterable
    {
        yield 'not an array' => ['body'];
        yield 'no body' => [['headers' => [], 'failure' => null]];
        yield 'headers that are not an array' => [['body' => 'body', 'headers' => 'headers', 'failure' => null]];
        yield 'failure that carries no envelope' => [['body' => 'body', 'headers' => [], 'failure' => ['message' => 'Could not decode the message.', 'code' => 0]]];
        yield 'failure with a code that is not an integer' => [['body' => 'body', 'headers' => [], 'failure' => ['encodedEnvelope' => [], 'message' => 'Could not decode the message.', 'code' => '0']]];
    }

    #[DataProvider('provideMalformedPlaintexts')]
    public function testEncryptedEnvelopeThatHoldsNoEncodedEnvelopeProducesDecodingFailure(mixed $plaintext)
    {
        $envelopes = new EnvelopeEncrypter(new InMemoryKms());
        $serializer = new EncryptingSerializer(new PhpSerializer(), $envelopes, 'messenger');
        $context = 'symfony/key-management/messenger/v1'.pack('n', 9).'messenger';

        $decoded = $serializer->decode(['body' => base64_encode($envelopes->encrypt('messenger', serialize($plaintext), $context))]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertInstanceOf(InvalidArgumentException::class, $decoded->getMessage()->getPrevious());
    }

    public function testFailureToDecryptKeepsTheBusOfTheMessage()
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter($kms), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus')]));
        $kms->down = true;

        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame('Could not decrypt the message: The backend is down.', $decoded->getMessage()->getMessage());
        $this->assertEquals([BusNameStamp::class => [new BusNameStamp('command.bus')]], $decoded->all());
    }

    public function testFailureToDecryptKeepsTheRetryCountOfTheMessage()
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter($kms), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new RedeliveryStamp(2)]));
        $kms->down = true;

        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame(2, RedeliveryStamp::getRetryCountFromEnvelope($decoded));
    }

    public static function provideRetryCountHeadersThatAreNoCount(): iterable
    {
        yield 'negative' => ['-1'];
        yield 'not a number' => ['one'];
        yield 'not an integer' => ['1.5'];
    }

    #[DataProvider('provideRetryCountHeadersThatAreNoCount')]
    public function testFailureToDecryptIgnoresARetryCountHeaderThatIsNoCount(string $retryCount)
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter($kms), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new RedeliveryStamp(2)]));
        $encoded['headers']['X-Symfony-Key-Management-Retry-Count'] = $retryCount;
        $kms->down = true;

        $this->assertNull($serializer->decode($encoded)->last(RedeliveryStamp::class));
    }

    public function testBusHeaderNamingAnotherBusProducesDecodingFailure()
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus')]));
        $encoded['headers']['X-Symfony-Key-Management-Bus'] = 'event.bus';

        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame($encoded, $decoded->getMessage()->encodedEnvelope);
        $this->assertSame([], $decoded->all());
    }

    public function testBusHeaderOnAMessageWithoutBusProducesDecodingFailure()
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242')));
        $encoded['headers']['X-Symfony-Key-Management-Bus'] = 'admin.bus';

        $decoded = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame([], $decoded->all());
    }

    #[DataProvider('provideSerializerChains')]
    public function testFailureToDecryptIsDecodedOnceTheCauseIsGone(SerializerInterface $inner, bool $signed)
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = self::createSerializer($inner, new EnvelopeEncrypter($kms), $signed);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()]));
        $kms->down = true;
        $failure = $serializer->decode($encoded);
        $kms->down = false;

        $decoded = $serializer->decode($serializer->encode($failure->with(new RedeliveryStamp(1))));

        $this->assertEquals(new DummyMessage('4242 4242'), $decoded->getMessage());
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($decoded));
        $this->assertEquals([new BusNameStamp('command.bus')], $decoded->all(BusNameStamp::class));
    }

    #[DataProvider('provideSerializerChains')]
    public function testFailureToDecryptAcrossRetriesIsDecodedOnceTheCauseIsGone(SerializerInterface $inner, bool $signed)
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = self::createSerializer($inner, new EnvelopeEncrypter($kms), $signed);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()]));
        $kms->down = true;
        $failure = $serializer->decode($encoded);
        $kms->down = false;
        $retried = $serializer->encode($failure->with(new RedeliveryStamp(1)));
        $kms->down = true;
        $failure = $serializer->decode($retried);
        $kms->down = false;

        $retried = $serializer->encode($failure->with(new RedeliveryStamp(2)));

        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($failure));
        $this->assertEquals(new DummyMessage('4242 4242'), $serializer->decode($failure->getMessage()->encodedEnvelope)->getMessage());
        $this->assertEquals(new DummyMessage('4242 4242'), $serializer->decode($retried)->getMessage());
        $this->assertSame(2, RedeliveryStamp::getRetryCountFromEnvelope($serializer->decode($retried)));
    }

    #[DataProvider('provideInnerSerializers')]
    public function testFailureToDecryptGrowsByItsStampsOnlyWhenSentAgain(SerializerInterface $inner)
    {
        $kms = new SwitchableKms(new InMemoryKms());
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter($kms), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage(str_repeat('4242 ', 10000)), [new BusNameStamp('command.bus')]));
        $kms->down = true;
        $failure = $serializer->decode($encoded);
        $kms->down = false;
        $retried = $serializer->encode($failure->with(new RedeliveryStamp(1)));
        $kms->down = true;
        $failure = $serializer->decode($retried);
        $kms->down = false;

        $retriedAgain = $serializer->encode($failure->with(new RedeliveryStamp(2)));

        $this->assertLessThan(1.1 * \strlen($retried['body']), \strlen($retriedAgain['body']));
    }

    #[DataProvider('provideSerializerChains')]
    public function testFailureOfTheInnerSerializerCarriesTheEncryptedEnvelope(SerializerInterface $inner, bool $signed)
    {
        $serializer = self::createSerializer(new FailingSerializer($inner), new EnvelopeEncrypter(new InMemoryKms()), $signed);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()]));

        $failure = $serializer->decode($encoded);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure->getMessage());
        $this->assertSame($encoded, $failure->getMessage()->encodedEnvelope);
        $this->assertSame('Could not decode the message.', $failure->getMessage()->getMessage());
        $this->assertEquals([new BusNameStamp('command.bus')], $failure->all(BusNameStamp::class));
    }

    #[DataProvider('provideSerializerChains')]
    public function testFailureOfTheInnerSerializerKeepsItsReasonWhenSentAgain(SerializerInterface $inner, bool $signed)
    {
        $inner = new FailingSerializer($inner);
        $serializer = self::createSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), $signed);
        $encoded = $serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()]));
        $failure = $serializer->decode($encoded);

        $failure = $serializer->decode($serializer->encode($failure->with(new RedeliveryStamp(1))));
        $inner->fixed = true;

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure->getMessage());
        $this->assertSame('Could not decode the message.', $failure->getMessage()->getMessage());
        $this->assertSame($encoded, $failure->getMessage()->encodedEnvelope);
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($failure));
        $this->assertEquals(new DummyMessage('4242 4242'), $serializer->decode($failure->getMessage()->encodedEnvelope)->getMessage());
    }

    #[DataProvider('provideSerializerChains')]
    public function testFailureOfTheInnerSerializerIsDecodedOnceTheCauseIsGone(SerializerInterface $inner, bool $signed)
    {
        $inner = new FailingSerializer($inner);
        $serializer = self::createSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), $signed);
        $failure = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()])));
        $inner->fixed = true;

        $decoded = $serializer->decode($serializer->encode($failure->with(new RedeliveryStamp(1))));

        $this->assertEquals(new DummyMessage('4242 4242'), $decoded->getMessage());
        $this->assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope($decoded));
    }

    #[DataProvider('provideInnerSerializers')]
    public function testFailureFromAnotherTransportIsLeftToItsSerializer(SerializerInterface $inner)
    {
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encodedByAnotherTransport = $inner->encode(new Envelope(new DummyMessage('4242 4242')));
        $failure = MessageDecodingFailedException::wrap($encodedByAnotherTransport, 'Could not decode the message.');

        $decoded = $serializer->decode($serializer->encode($failure->with(new SentToFailureTransportStamp('async'))));

        $this->assertInstanceOf(MessageDecodingFailedException::class, $decoded->getMessage());
        $this->assertSame($encodedByAnotherTransport, $decoded->getMessage()->encodedEnvelope);
        $this->assertEquals([new SentToFailureTransportStamp('async')], $decoded->all(SentToFailureTransportStamp::class));
    }

    #[DataProvider('provideInnerSerializers')]
    public function testFailureSentAgainHoldsItsEnvelopeOnce(SerializerInterface $inner)
    {
        $serializer = new EncryptingSerializer($inner, new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $encoded = $serializer->encode(new Envelope(new DummyMessage(str_repeat('4242 ', 10000))));

        $encodedFailure = $serializer->encode(MessageDecodingFailedException::wrap($encoded, 'Could not decode the message.')->with(new RedeliveryStamp(1)));

        $this->assertLessThan(2 * \strlen($encoded['body']), \strlen($encodedFailure['body']));
    }

    public static function provideCarriedBodies(): iterable
    {
        yield 'text' => ['{"content":"4242 4242"}'];
        yield 'base64' => ['NDI0MiA0MjQy'];
        yield 'base64 without its padding' => ['QQ'];
        yield 'base64 with unused bits' => ['QR=='];
        yield 'base64 with a space' => ['Q Q=='];
    }

    #[DataProvider('provideCarriedBodies')]
    public function testFailureKeepsTheEnvelopeItCarriesAsIs(string $body)
    {
        $serializer = new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger');
        $carried = ['body' => $body, 'headers' => ['type' => DummyMessage::class]];

        $decoded = $serializer->decode($serializer->encode(MessageDecodingFailedException::wrap($carried, 'Could not decode the message.')));

        $this->assertSame($carried, $decoded->getMessage()->encodedEnvelope);
    }

    public function testComposesWithSigningSerializer()
    {
        $serializer = new SigningSerializer(new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), 'messenger'), 'secret');
        $envelope = new Envelope(new DummyMessage('4242 4242'), [new BusNameStamp('command.bus'), TrustStamp::trusted()]);

        $encoded = $serializer->encode($envelope);
        $decoded = $serializer->decode($encoded);

        $this->assertSame(['X-Symfony-Key-Management-Bus'], json_decode($encoded['headers']['Sign-Headers'], true));
        $this->assertEquals($envelope->getMessage(), $decoded->getMessage());
        $this->assertTrue($decoded->last(TrustStamp::class)?->isTrusted());
    }

    public function testRejectsKeyOverflowingItsLengthField()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The key of an encrypting serializer is at most 65535 bytes long, 65536 given.');

        new EncryptingSerializer(new PhpSerializer(), new EnvelopeEncrypter(new InMemoryKms()), str_repeat('k', 0x10000));
    }

    private static function createSerializer(SerializerInterface $inner, EnvelopeEncrypter $envelopes, bool $signed): SerializerInterface
    {
        $serializer = new EncryptingSerializer($inner, $envelopes, 'messenger');

        return $signed ? new SigningSerializer($serializer, 'secret') : $serializer;
    }

    private static function createFailedEnvelope(): Envelope
    {
        return new Envelope(new DummyMessage('4242 4242'), [
            new BusNameStamp('command.bus'),
            new RedeliveryStamp(1),
            new ErrorDetailsStamp(\RuntimeException::class, 23505, 'Duplicate key "alice@example.com".'),
        ]);
    }
}
