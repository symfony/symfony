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
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyLegacySerializable;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageEnum;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageWithLegacySerializable;
use Symfony\Component\Messenger\Tests\Fixtures\DummyStampHoldingAnObject;
use Symfony\Component\Messenger\Tests\Fixtures\DummyUnloadedMessageEnum;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;

// Force-load the deprecated-Serializable fixture under an error handler that swallows
// the PHP deprecation it triggers at class-declaration time.
$errorHandler = set_error_handler(static function (int $errno, string $errstr) use (&$errorHandler) {
    if (\E_DEPRECATED === $errno && str_contains($errstr, 'Serializable interface')) {
        return true;
    }

    return $errorHandler ? $errorHandler(...\func_get_args()) : false;
});

try {
    class_exists(DummyLegacySerializable::class);
} finally {
    restore_error_handler();
}

class PhpSerializerTest extends TestCase
{
    public function testEncodedIsDecodable()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = new Envelope(new DummyMessage('Hello'));

        $encoded = $serializer->encode($envelope);
        $this->assertStringNotContainsString("\0", $encoded['body'], 'Does not contain the binary characters');
        $this->assertEquals($envelope, $serializer->decode($encoded));
    }

    public function testDecodingFailsWithMissingBodyKey()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode([]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithABodyThatIsNotAString()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode(['body' => ['foo']]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithBadFormat()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode([
            'body' => '{"message": "bar"}',
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithBadBase64Body()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode([
            'body' => 'x',
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingRejectsABodyWithCharactersOutsideTheBase64Alphabet()
    {
        $serializer = $this->createPhpSerializer();
        $body = base64_encode($serializer->encode(new Envelope(new DummyMessage('Hello')))['body']);

        $envelope = $serializer->decode(['body' => $body.'!']);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertStringContainsString('Could not decode the envelope body', $envelope->getMessage()->getMessage());
    }

    public function testDecodingAcceptsAWrappedBase64Body()
    {
        $serializer = $this->createPhpSerializer();
        $body = base64_encode($serializer->encode(new Envelope(new DummyMessage('Hello')))['body']);

        // transports may wrap the payload; base64_decode() skips whitespace in strict mode too
        $envelope = $serializer->decode(['body' => chunk_split($body, 20, "\n")]);

        $this->assertInstanceOf(DummyMessage::class, $envelope->getMessage());
    }

    public function testDecodingFailsWithBadClass()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode([
            'body' => 'O:13:"ReceivedSt0mp":0:{}',
        ]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    public function testDecodingFailsForPropertyTypeMismatch()
    {
        $serializer = $this->createPhpSerializer();
        $encodedEnvelope = $serializer->encode(new Envelope(new DummyMessage('true')));
        // Simulate a change of property type in the code base
        $encodedEnvelope['body'] = str_replace('s:4:\"true\"', 'b:1', $encodedEnvelope['body']);

        $envelope = $serializer->decode($encodedEnvelope);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
    }

    #[DataProvider('provideEnvelopesThatFailToDecode')]
    public function testDecodingFailureKeepsTheBusNameStamp(object $message, string $search, string $replace)
    {
        $serializer = $this->createPhpSerializer();
        $encodedEnvelope = $serializer->encode(new Envelope($message, [new BusNameStamp('command.bus'), new RedeliveryStamp(1), new SentToFailureTransportStamp('transport')]));
        $encodedEnvelope['body'] = str_replace($search, $replace, $encodedEnvelope['body']);

        $envelope = $serializer->decode($encodedEnvelope);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertEquals([BusNameStamp::class => [new BusNameStamp('command.bus')]], $envelope->all());
    }

    public static function provideEnvelopesThatFailToDecode(): iterable
    {
        yield 'property type mismatch' => [new DummyMessage('true'), 's:4:\"true\"', 'b:1'];
        yield 'Serializable class not found' => [new DummyMessageWithLegacySerializable(new DummyLegacySerializable('15.98')), 'DummyLegacySerializable', 'OupsyLegacySerializable'];
    }

    public function testDecodingFailureCanBeEncodedWhenExceptionArgumentsAreRecorded()
    {
        $serializer = $this->createPhpSerializer();
        $encodedEnvelope = $serializer->encode(new Envelope(new DummyMessage('true')));
        $encodedEnvelope['body'] = str_replace('s:4:\"true\"', 'b:1', $encodedEnvelope['body']);
        $call = static fn (\Closure $closure) => $closure();

        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

        try {
            $failed = $call(static fn () => $serializer->decode($encodedEnvelope));
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }

        $envelope = $serializer->decode($serializer->encode($failed->with(new RedeliveryStamp(1))));
        $failure = $envelope->getMessage();

        $this->assertInstanceOf(MessageDecodingFailedException::class, $failure);
        $this->assertSame($failed->getMessage()->getMessage(), $failure->getMessage());
        $this->assertSame($failed->getMessage()->getCode(), $failure->getCode());
        $this->assertSame($encodedEnvelope, $failure->encodedEnvelope);
        $this->assertSame(1, $envelope->last(RedeliveryStamp::class)?->getRetryCount());
    }

    public function testEncodedSkipsNonEncodeableStamps()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = new Envelope(new DummyMessage('Hello'), [
            new DummyPhpSerializerNonSendableStamp(),
        ]);

        $encoded = $serializer->encode($envelope);
        $this->assertStringNotContainsString('DummyPhpSerializerNonSendableStamp', $encoded['body']);
    }

    public function testEncodedHandledStampsKeepTheHandlerNamesButNotTheResults()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = new Envelope(new DummyMessage('Hello'), [
            new HandledStamp(static fn () => null, 'handler_a'),
            new HandledStamp('result', 'handler_b'),
        ]);

        $decodedEnvelope = $serializer->decode($serializer->encode($envelope));

        $this->assertEquals([new HandledStamp(null, 'handler_a'), new HandledStamp(null, 'handler_b')], $decodedEnvelope->all(HandledStamp::class));
    }

    public function testDecodingSkipsNonSendableStamps()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode(['body' => addslashes(serialize(new Envelope(new DummyMessage('Hello'), [
            new BusNameStamp('a'),
            new DummyPhpSerializerNonSendableStamp(),
            new DelayStamp(1),
            new BusNameStamp('b'),
        ])))]);

        $this->assertEquals(new Envelope(new DummyMessage('Hello'), [new BusNameStamp('a'), new DelayStamp(1), new BusNameStamp('b')]), $envelope);
        $this->assertSame([BusNameStamp::class, DelayStamp::class], array_keys($envelope->all()));
    }

    public function testDecodingFailsWhenAStampIsFiledUnderAnotherClass()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode(['body' => addslashes(self::serializeEnvelope([
            'stamps' => [BusNameStamp::class => [new BusNameStamp('a'), new DummyPhpSerializerNonSendableStamp()]],
            'message' => new DummyMessage('Hello'),
        ]))]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame('Could not decode Envelope: Cannot unserialize '.Envelope::class, $envelope->getMessage()->getMessage());
    }

    public function testDecodingFailsWithMalformedEnvelopes()
    {
        $serializer = $this->createPhpSerializer();

        foreach ([
            'stamps that are not an array' => ['stamps' => 'foo', 'message' => new DummyMessage('Hello')],
            'stamps that are not in arrays' => ['stamps' => [BusNameStamp::class => new BusNameStamp('a')], 'message' => new DummyMessage('Hello')],
            'an empty array of stamps' => ['stamps' => [BusNameStamp::class => []], 'message' => new DummyMessage('Hello')],
            'a stamp that is not a stamp' => ['stamps' => [DummyMessage::class => [new DummyMessage('Hello')]], 'message' => new DummyMessage('Hello')],
            'no message' => ['stamps' => []],
            'a message that is not an object' => ['stamps' => [], 'message' => 'Hello'],
        ] as $case => $properties) {
            $envelope = $serializer->decode(['body' => addslashes(self::serializeEnvelope($properties))]);

            $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage(), $case);
            $this->assertStringStartsWith('Could not decode Envelope: ', $envelope->getMessage()->getMessage(), $case);
        }
    }

    public function testDecodingFailsWhenThePayloadIsNotAnEnvelope()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = $serializer->decode(['body' => addslashes(serialize(new DummyMessage('Hello')))]);

        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame('Could not decode message into an Envelope.', $envelope->getMessage()->getMessage());
    }

    public function testDecodingFailsWhenTheBodyWritesTheMessageAsAnIncompleteObject()
    {
        $serializer = new PhpSerializer();
        $header = \sprintf('O:%d:"%s":1:{', \strlen(DummyMessage::class), DummyMessage::class);
        $body = str_replace($header, 'O:22:"__PHP_Incomplete_Class":2:{s:27:"__PHP_Incomplete_Class_Name";'.serialize(DummyMessage::class), serialize(new Envelope(new DummyMessage('Hello'))));

        // serialize() writes this object back as a DummyMessage
        $this->assertInstanceOf(DummyMessage::class, unserialize(serialize(unserialize($body)))->getMessage());

        $envelope = $serializer->decode(['body' => addslashes($body)]);
        $this->assertInstanceOf(MessageDecodingFailedException::class, $envelope->getMessage());
        $this->assertSame('Could not decode Envelope: The message cannot be an instance of "__PHP_Incomplete_Class".', $envelope->getMessage()->getMessage());
    }

    public function testNonUtf8IsBase64Encoded()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = new Envelope(new DummyMessage("\xE9"));

        $encoded = $serializer->encode($envelope);
        $this->assertTrue((bool) preg_match('//u', $encoded['body']), 'Encodes non-UTF8 payloads');
        $this->assertEquals($envelope, $serializer->decode($encoded));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageType()
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/messenger 8.2: The "%s::getMessageType()" method is deprecated, "%s" does not need it when it signs every message.', PhpSerializer::class, SigningSerializer::class));

        $serializer = $this->createPhpSerializer();

        $this->assertSame(DummyMessage::class, $serializer->getMessageType($serializer->encode(new Envelope(new DummyMessage('Hello')))));
        // base64-encoded body (non-UTF8 payload)
        $this->assertSame(DummyMessage::class, $serializer->getMessageType($serializer->encode(new Envelope(new DummyMessage("\xE9")))));
        $this->assertSame(DummyMessageEnum::class, $serializer->getMessageType($serializer->encode(new Envelope(DummyMessageEnum::A))));
    }

    #[DataProvider('provideMessagesOfClassesThatAreNotLoaded')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeDoesNotAutoloadClassesNamedByTheBody(string $message, string $expectedType)
    {
        $this->assertSame($expectedType, $this->getMessageTypeWithoutAutoloading($message));
    }

    public static function provideMessagesOfClassesThatAreNotLoaded(): iterable
    {
        yield 'object' => ['O:25:"Unknown\Missing\ClassName":0:{}', 'Unknown\Missing\ClassName'];
        yield 'enum case' => ['E:33:"Unknown\Missing\EnumName:CaseName";', 'Unknown\Missing\EnumName'];
        yield 'object holding an enum case' => ['O:25:"Unknown\Missing\ClassName":1:{s:4:"case";E:33:"Unknown\Missing\EnumName:CaseName";}', 'Unknown\Missing\ClassName'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeOfAnEnumWhoseClassIsNotLoadedYet()
    {
        $this->assertFalse(enum_exists(DummyUnloadedMessageEnum::class, false));
        $case = DummyUnloadedMessageEnum::class.':A';

        $this->assertSame(DummyUnloadedMessageEnum::class, $this->getMessageTypeWithoutAutoloading('E:'.\strlen($case).':"'.$case.'";'));
        $this->assertFalse(enum_exists(DummyUnloadedMessageEnum::class, false));
    }

    #[DataProvider('provideMessagesThatAStampHoldsToo')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeOfAMessageThatAStampHoldsToo(string $body, string $expectedType)
    {
        $this->assertSame($expectedType, $this->getMessageTypeOfBodyWithoutAutoloading($body));
    }

    public static function provideMessagesThatAStampHoldsToo(): iterable
    {
        $message = new DummyMessage('hello');
        $body = serialize(new Envelope($message, [new DummyStampHoldingAnObject($message)]));

        yield 'carrying an enum case whose class is not loaded' => [str_replace('s:5:"hello"', 'E:33:"Unknown\Missing\EnumName:CaseName"', $body), DummyMessage::class];
        yield 'carrying a string that contains "C:"' => [str_replace('s:5:"hello"', 's:6:"C:\foo"', $body), DummyMessage::class];

        $body = serialize(new Envelope(DummyMessageEnum::A, [new DummyStampHoldingAnObject(DummyMessageEnum::A)]));

        yield 'enum case whose class is not loaded' => [str_replace(serialize(DummyMessageEnum::A), 'E:33:"Unknown\Missing\EnumName:CaseName";', $body), 'Unknown\Missing\EnumName'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeWithLegacySerializableProperty()
    {
        $serializer = $this->createPhpSerializer();

        $envelope = new Envelope(new DummyMessageWithLegacySerializable(new DummyLegacySerializable('15.98')));
        $encoded = $serializer->encode($envelope);

        $errors = [];
        set_error_handler(static function ($_, $msg) use (&$errors): bool {
            $errors[] = $msg;

            return true;
        }, \E_ALL & ~\E_USER_DEPRECATED);

        try {
            $type = $serializer->getMessageType($encoded);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(DummyMessageWithLegacySerializable::class, $type);
        $this->assertSame([], $errors, 'getMessageType() should not emit PHP warnings.');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeReturnsNullForUndeterminableBody()
    {
        $serializer = $this->createPhpSerializer();

        $this->assertNull($serializer->getMessageType([]));
        $this->assertNull($serializer->getMessageType(['body' => '']));
        $this->assertNull($serializer->getMessageType(['body' => 'definitely not serialized data']));
        $this->assertNull($serializer->getMessageType(['body' => addslashes(serialize(123))]));
        $this->assertNull($serializer->getMessageType(['body' => addslashes(serialize(new DummyMessage('Hello')))]));
    }

    #[DataProvider('provideAdversarialBodies')]
    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testGetMessageTypeRejectsOrMatchesPhpForAdversarialBody(string $body, ?string $expected)
    {
        $this->assertSame($expected, $this->createPhpSerializer()->getMessageType(['body' => addslashes($body)]));
    }

    public static function provideAdversarialBodies(): iterable
    {
        $stampsKey = 's:44:"'."\0".'Symfony\\Component\\Messenger\\Envelope'."\0".'stamps";';
        $messageKey = 's:45:"'."\0".'Symfony\\Component\\Messenger\\Envelope'."\0".'message";';
        $envelopePrefix = 'O:36:"Symfony\\Component\\Messenger\\Envelope"';

        yield 'reversed property order: still finds message by key' => [
            $envelopePrefix.':2:{'.$messageKey.'O:8:"stdClass":0:{}'.$stampsKey.'a:0:{}}',
            'stdClass',
        ];

        yield 'duplicate message keys: returns last value (PHP semantics)' => [
            $envelopePrefix.':3:{'.$stampsKey.'a:0:{}'.$messageKey.'O:5:"First":0:{}'.$messageKey.'O:6:"Second":0:{}}',
            'Second',
        ];

        $enumClass = DummyMessageEnum::class;
        $enumPayload = $enumClass.':A';
        yield 'enum message: returns class name without case suffix' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.'E:'.\strlen($enumPayload).':"'.$enumPayload.'";}',
            $enumClass,
        ];

        yield 'stamp string value containing message-key bytes: rejected as PHP rejects the malformed stamps' => (static function () use ($stampsKey, $messageKey, $envelopePrefix): array {
            $decoy = $messageKey.'O:5:"PWNED":0:{}';
            $stamps = 'a:1:{i:0;s:'.\strlen($decoy).':"'.$decoy.'";}';

            return [
                $envelopePrefix.':2:{'.$stampsKey.$stamps.$messageKey.'O:6:"Honest":0:{}}',
                null,
            ];
        })();

        yield 'C: opaque payload containing message-key bytes: ignored' => (static function () use ($stampsKey, $messageKey, $envelopePrefix): array {
            $opaque = $messageKey.'O:8:"PWNED999":0:{}';
            $stamps = 'a:1:{i:0;C:6:"FakeOp":'.\strlen($opaque).':{'.$opaque.'}}';

            return [
                $envelopePrefix.':2:{'.$stampsKey.$stamps.$messageKey.'O:7:"Honest1":0:{}}',
                'Honest1',
            ];
        })();

        // unserialize() reads the length of a property name as an integer, so a name written with
        // leading zeros denotes the very same property and wins by the same last-wins rule. Each of
        // these carries an opaque "C:" payload so the in-PHP scanner runs rather than the fast path.
        $opaqueStamp = 'a:1:{i:0;C:6:"FakeOp":2:{ok}}';
        $nonCanonicalKeys = [
            'private, one leading zero' => 's:045:"'."\0".'Symfony\Component\Messenger\Envelope'."\0".'message";',
            'private, two leading zeros' => 's:0045:"'."\0".'Symfony\Component\Messenger\Envelope'."\0".'message";',
            'protected, leading zero' => 's:010:"'."\0*\0".'message";',
            'public, leading zero' => 's:07:"message";',
        ];

        foreach ($nonCanonicalKeys as $label => $nonCanonicalKey) {
            yield 'non-canonical message key length ('.$label.'): returns the value PHP keeps' => [
                $envelopePrefix.':3:{'.$stampsKey.$opaqueStamp.$messageKey.'O:6:"First1":0:{}'.$nonCanonicalKey.'O:7:"Second1":0:{}}',
                'Second1',
            ];
        }

        yield 'trailing garbage after envelope: rejected' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.'O:8:"stdClass":0:{}}garbage',
            null,
        ];

        yield 'wrong declared property count vs actual pairs: rejected' => [
            $envelopePrefix.':3:{'.$stampsKey.'a:0:{}'.$messageKey.'O:8:"stdClass":0:{}}',
            null,
        ];

        yield 'message value is a reference to the envelope itself: safely resolves to Envelope' => [
            // PHP unserialize() resolves r:1; to the envelope itself; the resulting class
            // name (Envelope) is harmless when fed back to SigningSerializer because
            // Envelope is virtually never registered as a signed message type.
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.'r:1;}',
            Envelope::class,
        ];

        yield 'message value is a reference, after a C: payload: rejected as the values that the payload unserializes are numbered too' => [
            $envelopePrefix.':2:{'.$stampsKey.$opaqueStamp.$messageKey.'r:3;}',
            null,
        ];

        yield 'capital-S binary-string format (not produced by serialize()): rejected' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}S:45:"\\00Symfony\\\\Component\\\\Messenger\\\\Envelope\\00message";O:6:"Signed":0:{}}',
            null,
        ];

        $messageWithAClassNameProperty = 'O:6:"Signed":2:{s:27:"__PHP_Incomplete_Class_Name";s:8:"stdClass";s:4:"data";%s}';

        yield 'message property named like the class name of incomplete objects: returns the class of the message' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.\sprintf($messageWithAClassNameProperty, 'N;').'}',
            'Signed',
        ];

        yield 'message property named like the class name of incomplete objects, next to a string that contains "C:": returns the class of the message' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.\sprintf($messageWithAClassNameProperty, 's:2:"C:";').'}',
            'Signed',
        ];

        yield 'message property named like the class name of incomplete objects, next to an enum case whose class is not loaded: returns the class of the message' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.\sprintf($messageWithAClassNameProperty, 'E:33:"Unknown\Missing\EnumName:CaseName";').'}',
            'Signed',
        ];

        yield 'message property named like the class name of incomplete objects, in the capital-S format: rejected' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$messageKey.'O:6:"Signed":1:{S:27:"__PHP_Incomplete_Class_Nam\65";s:8:"stdClass";}}',
            null,
        ];

        yield 'no message key in envelope: returns null' => [
            $envelopePrefix.':1:{'.$stampsKey.'a:0:{}}',
            null,
        ];

        $protectedMessageKey = 's:10:"'."\0*\0".'message";';
        $publicMessageKey = 's:7:"message";';

        yield 'protected-form message key: scanner recognizes it (PHP routes it to $message)' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$protectedMessageKey.'O:8:"stdClass":0:{}}',
            'stdClass',
        ];

        yield 'public-form message key: scanner recognizes it (PHP routes it to $message)' => [
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}'.$publicMessageKey.'O:8:"stdClass":0:{}}',
            'stdClass',
        ];

        yield 'private-form message key with unrelated class name: not recognized' => [
            // PHP only routes "\0<ClassName>\0prop" to Envelope::$prop when <ClassName>
            // matches the declaring class. So "\0Unrelated\0message" is just a stray
            // dynamic-like property; Envelope::$message stays uninitialized.
            $envelopePrefix.':2:{'.$stampsKey.'a:0:{}s:17:"'."\0".'Unrelated'."\0".'message";O:8:"stdClass":0:{}}',
            null,
        ];

        yield 'signature bypass attempt: scanner must catch the public-form last-wins override' => [
            // PHP last-wins → $message = Signed; scanner that ignored public-form key
            // would return "Unsigned" and let SigningSerializer fall through.
            $envelopePrefix.':3:{'.$stampsKey.'a:0:{}'.$messageKey.'O:8:"Unsigned":0:{}'.$publicMessageKey.'O:6:"Signed":0:{}}',
            'Signed',
        ];

        // Deeply nested stamps: PHP unserialize() refuses past unserialize_max_depth (4096
        // by default). The scanner must refuse rather than burning CPU descending recursively.
        $deepNesting = str_repeat('a:1:{i:0;', 10_000).'s:0:"";'.str_repeat('}', 10_000);
        yield 'deeply nested stamps (DoS guard)' => [
            $envelopePrefix.':2:{'.$stampsKey.$deepNesting.$messageKey.'O:8:"stdClass":0:{}}',
            null,
        ];
    }

    protected function createPhpSerializer(): PhpSerializer
    {
        return new PhpSerializer();
    }

    private function getMessageTypeWithoutAutoloading(string $message): ?string
    {
        return $this->getMessageTypeOfBodyWithoutAutoloading(str_replace('O:8:"stdClass":0:{}', $message, serialize(new Envelope(new \stdClass()))));
    }

    private function getMessageTypeOfBodyWithoutAutoloading(string $body): ?string
    {
        $requested = [];
        $autoloader = static function (string $class) use (&$requested) {
            $requested[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $type = $this->createPhpSerializer()->getMessageType(['body' => addslashes($body)]);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertSame([], $requested, 'getMessageType() must not autoload any class.');

        return $type;
    }

    private static function serializeEnvelope(array $properties): string
    {
        $serializedProperties = '';

        foreach ($properties as $name => $value) {
            $serializedProperties .= serialize("\0".Envelope::class."\0".$name).serialize($value);
        }

        return \sprintf('O:%d:"%s":%d:{%s}', \strlen(Envelope::class), Envelope::class, \count($properties), $serializedProperties);
    }
}

class DummyPhpSerializerNonSendableStamp implements NonSendableStampInterface
{
}
