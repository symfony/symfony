<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Stamp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\Serialization\Normalizer\FlattenExceptionNormalizer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer as SymfonySerializer;

class ErrorDetailsStampTest extends TestCase
{
    public function testGetters()
    {
        $exception = new \Exception('exception message');
        $flattenException = FlattenException::createFromThrowable($exception);
        $flattenException->setTrace([], $exception->getFile(), $exception->getLine());

        $stamp = ErrorDetailsStamp::create($exception);

        $this->assertSame(\Exception::class, $stamp->getExceptionClass());
        $this->assertSame('exception message', $stamp->getExceptionMessage());
        $this->assertEquals($flattenException, $stamp->getFlattenException());
    }

    public function testUnwrappingHandlerFailedException()
    {
        $wrappedException = new \Exception('I am inside', 123);
        $envelope = new Envelope(new \stdClass());
        $exception = new HandlerFailedException($envelope, [$wrappedException]);
        $flattenException = FlattenException::createFromThrowable($wrappedException);
        $flattenException->setTrace([], $wrappedException->getFile(), $wrappedException->getLine());

        $stamp = ErrorDetailsStamp::create($exception);

        $this->assertSame(\Exception::class, $stamp->getExceptionClass());
        $this->assertSame('I am inside', $stamp->getExceptionMessage());
        $this->assertSame(123, $stamp->getExceptionCode());
        $this->assertEquals($flattenException, $stamp->getFlattenException());
    }

    public function testStripsTraceFromNestedExceptions()
    {
        $deepestException = new \Exception('I am the deepest');
        $nestedException = new \Exception('I am nested', 0, $deepestException);
        $exception = new \Exception('I am on top', 0, $nestedException);

        $stamp = ErrorDetailsStamp::create($exception);
        $flattenException = $stamp->getFlattenException();

        $this->assertNotNull($flattenException);
        $nested = $flattenException->getPrevious();
        $this->assertNotNull($nested);
        $deepest = $nested->getPrevious();
        $this->assertNotNull($deepest);

        $this->assertCount(1, $flattenException->getTrace());
        $this->assertCount(1, $nested->getTrace());
        $this->assertCount(1, $deepest->getTrace());
        $this->assertNotSame('', $nested->getTraceAsString());
        $this->assertNotSame('', $deepest->getTraceAsString());
    }

    public function testInvalidUtf8IsReplacedInMessages()
    {
        $deepestException = new \DomainException("I am the d\xE9epest", 3);
        $nestedException = new \LogicException('I am nésted', 2, $deepestException);
        $exception = new \RuntimeException("I am on t\xF6p", 1, $nestedException);

        $stamp = ErrorDetailsStamp::create($exception);

        $this->assertSame(\RuntimeException::class, $stamp->getExceptionClass());
        $this->assertSame(1, $stamp->getExceptionCode());
        $this->assertSame("I am on t\u{FFFD}p", $stamp->getExceptionMessage());

        $flattenException = $stamp->getFlattenException();
        $this->assertSame("I am on t\u{FFFD}p", $flattenException->getMessage());
        $this->assertSame('I am nésted', $flattenException->getPrevious()->getMessage());
        $this->assertSame(\DomainException::class, $flattenException->getPrevious()->getPrevious()->getClass());
        $this->assertSame(3, $flattenException->getPrevious()->getPrevious()->getCode());
        $this->assertSame("I am the d\u{FFFD}epest", $flattenException->getPrevious()->getPrevious()->getMessage());
    }

    #[DataProvider('provideValidMessages')]
    public function testValidMessagesAreLeftUntouched(string $message)
    {
        $stamp = ErrorDetailsStamp::create(new \RuntimeException($message, 0, new \LogicException($message)));

        $this->assertSame($message, $stamp->getExceptionMessage());
        $this->assertSame($message, $stamp->getFlattenException()->getMessage());
        $this->assertSame($message, $stamp->getFlattenException()->getPrevious()->getMessage());
    }

    public static function provideValidMessages(): iterable
    {
        yield 'empty' => [''];
        yield 'ASCII' => ["A \"quoted\" path: C:\\tmp/file.txt\n\tand a control character \x00"];
        yield 'multibyte' => ["Échec : привет, 你好, \u{1F600}, \u{2028}"];
        yield 'JSON literal' => ['null'];
    }

    public function testDeserialization()
    {
        $exception = new \Exception('exception message');
        $stamp = ErrorDetailsStamp::create($exception);

        // FlattenExceptionNormalizer drops trace args, mirror that on the expected stamp
        $flattenException = $stamp->getFlattenException();
        $trace = \array_map(static function (array $frame): array {
            unset($frame['args']);

            return $frame;
        }, $flattenException->getTrace());
        (new \ReflectionProperty(FlattenException::class, 'trace'))->setValue($flattenException, $trace);

        $serializer = new Serializer(
            new SymfonySerializer([
                new ArrayDenormalizer(),
                new FlattenExceptionNormalizer(),
                new ObjectNormalizer(),
            ], [new JsonEncoder()])
        );

        $deserializedEnvelope = $serializer->decode($serializer->encode(new Envelope(new \stdClass(), [$stamp])));

        $deserializedStamp = $deserializedEnvelope->last(ErrorDetailsStamp::class);
        $this->assertInstanceOf(ErrorDetailsStamp::class, $deserializedStamp);
        $this->assertEquals($stamp, $deserializedStamp);
    }

    public function testRecoverableExceptionSkipsFlattenException()
    {
        $exception = new RecoverableTestException('recoverable message', 10);

        $stamp = ErrorDetailsStamp::create($exception);

        $this->assertSame($exception::class, $stamp->getExceptionClass());
        $this->assertSame('recoverable message', $stamp->getExceptionMessage());
        $this->assertSame(10, $stamp->getExceptionCode());
        $this->assertNull($stamp->getFlattenException());
    }

    public function testEqualsUsesFlattenExceptionLocation()
    {
        $exceptionA = new \RuntimeException('same');
        $exceptionB = new \RuntimeException('same');

        $stampA = ErrorDetailsStamp::create($exceptionA);
        $stampB = ErrorDetailsStamp::create($exceptionB);

        $this->assertFalse($stampA->equals($stampB));
    }

    public function testEqualsFallsBackToExceptionDetailsWithoutFlattenException()
    {
        $exceptionA = new RecoverableTestException('recoverable', 123);
        $exceptionB = new RecoverableTestException('recoverable', 123);

        $stampA = ErrorDetailsStamp::create($exceptionA);
        $stampB = ErrorDetailsStamp::create($exceptionB);

        $this->assertTrue($stampA->equals($stampB));
    }

    public function testEqualsAfterRoundTripOfAnInvalidUtf8Message()
    {
        $serializer = new Serializer();
        $exception = new RecoverableTestException("recover\xE9", 123);

        $decoded = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'), [ErrorDetailsStamp::create($exception)])))->last(ErrorDetailsStamp::class);

        $this->assertTrue($decoded->equals(ErrorDetailsStamp::create($exception)));
    }

    public function testEqualsAfterXmlRoundTrip()
    {
        $serializer = new Serializer(null, 'xml');

        foreach ([
            ErrorDetailsStamp::create(new RecoverableTestException('recoverable', 123)),
            ErrorDetailsStamp::create(new StringCodeTestException('23000')),
            new ErrorDetailsStamp(StringCodeTestException::class, '23000', 'string code'),
        ] as $stamp) {
            $decoded = $serializer->decode($serializer->encode(new Envelope(new DummyMessage('Hello'), [$stamp])))->last(ErrorDetailsStamp::class);

            $this->assertTrue($decoded->equals($stamp));
        }
    }
}

class RecoverableTestException extends \RuntimeException implements RecoverableExceptionInterface
{
    public function getRetryDelay(): ?int
    {
        return null;
    }
}

class StringCodeTestException extends \RuntimeException
{
    public function __construct(string $code)
    {
        parent::__construct('string code');
        $this->code = $code;
    }
}
