<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\Controller\ArgumentResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UploadedFileDenormalizer;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Tests\Fixtures\Attribute\Buz;
use Symfony\Component\HttpKernel\Tests\Fixtures\Controller\BasicTypesController;
use Symfony\Component\HttpKernel\Tests\Fixtures\Controller\ControllerAttributesController;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Validator\ValidatorBuilder;

class RequestPayloadValueResolverTest extends TestCase
{
    private const string FIXTURES_BASE_PATH = __DIR__.'/../../Fixtures/Controller/ArgumentResolver/UploadedFile';

    public function testNotTypedArgument()
    {
        $resolver = new RequestPayloadValueResolver(
            new Serializer(),
            (new ValidatorBuilder())->getValidator(),
        );

        $argument = new ArgumentMetadata('notTyped', null, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['HTTP_CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Could not resolve the "$notTyped" controller argument: argument should be typed.');

        $resolver->onKernelControllerArguments($event);
    }

    public function testDefaultValueArgument()
    {
        $payload = new RequestPayload(50);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
           ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer(), $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, true, $payload, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    public function testQueryDefaultValueArgument()
    {
        $payload = new RequestPayload(50);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer(), $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, true, $payload, false, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'GET');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    public function testNullableValueArgument()
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]), $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, true, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([null], $event->getArguments());
    }

    public function testQueryNullableValueArgument()
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]), $validator);

        $argument = new ArgumentMetadata('valid', QueryPayload::class, false, false, null, true, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'GET');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([null], $event->getArguments());
    }

    public function testMapQueryStringEmpty()
    {
        $payload = new RequestPayload(50);
        $denormalizer = new RequestPayloadDenormalizer($payload);
        $serializer = new Serializer([$denormalizer]);
        $resolver = new RequestPayloadValueResolver($serializer);
        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(mapWhenEmpty: true),
        ]);
        $request = Request::create('/', 'GET');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$payload], $event->getArguments());
    }

    public function testMapRequestPayloadEmpty()
    {
        $payload = new RequestPayload(50);
        $denormalizer = new RequestPayloadDenormalizer($payload);
        $serializer = new Serializer([$denormalizer]);
        $resolver = new RequestPayloadValueResolver($serializer);
        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(mapWhenEmpty: true),
        ]);
        $request = Request::create('/', 'POST');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$payload], $event->getArguments());
    }

    public function testNullPayloadAndNotDefaultOrNullableArgument()
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]), $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
        }
    }

    public function testRequestPayloadWithoutContentTypeOnNullableArgumentReturnsNull()
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer(), $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, true, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([null], $event->getArguments());
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testMapRequestPayloadWithUploadedFilesOnly(bool $hasDefaultValue, bool $isNullable)
    {
        $image = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');

        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFileAndScalars::class, false, $hasDefaultValue, null, $isNullable, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], ['image' => $image], ['CONTENT_TYPE' => 'multipart/form-data; boundary=foo']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertInstanceOf(RequestPayloadWithFileAndScalars::class, $payload);
        $this->assertSame($image, $payload->image);
    }

    public function testMapRequestPayloadWithUploadedFilesOnlyValidatesMissingProperties()
    {
        $image = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');

        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())->method('validate');
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFile::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], ['image' => $image], ['CONTENT_TYPE' => 'multipart/form-data; boundary=foo']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('price', $e->getPrevious()->getViolations()[0]->getPropertyPath());
        }
    }

    public function testQueryNullPayloadAndNotDefaultOrNullableArgument()
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver(new Serializer([new ObjectNormalizer()]), $validator);

        $argument = new ArgumentMetadata('valid', QueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'GET');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public function testWithoutValidatorAndCouldNotDenormalize()
    {
        $content = '{"price": 50, "title": ["not a string"]}';
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertInstanceOf(PartialDenormalizationException::class, $e->getPrevious());
        }
    }

    public function testValidationNotPassed()
    {
        $content = '{"price": 50.0, "title": ["not a string"]}';
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('title: This value should be of type string.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertSame(422, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type string.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testControllerAttributeListenersRunBeforePayloadMapping()
    {
        $content = '{"price": 50.0, "title": ["not a string"]}';
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $resolver = new RequestPayloadValueResolver($serializer, (new ValidatorBuilder())->getValidator());

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, [new ControllerAttributesController(), 'buzAction'], $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($resolver);
        $dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER_ARGUMENTS => [Buz::class => true],
        ]));
        $dispatcher->addListener(KernelEvents::CONTROLLER_ARGUMENTS.'.'.Buz::class, static function () {
            throw new \RuntimeException('Access denied by a controller attribute listener.');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Access denied by a controller attribute listener.');

        $dispatcher->dispatch($event, KernelEvents::CONTROLLER_ARGUMENTS);
    }

    public function testValidationFailedOnInvalidBackedEnum()
    {
        $content = '{"method": "INVALID"}';
        $serializer = new Serializer([new BackedEnumNormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', RequestPayloadWithBackedEnum::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $validationFailedException = $e->getPrevious();
            $this->assertSame(422, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertContains($validationFailedException->getViolations()[0]->getMessage(), [
                'This value was of an unexpected type.',
                'This value should be of type int|string.',
                'The data must belong to a backed enumeration of type Symfony\\Component\\HttpKernel\\Tests\\Controller\\ArgumentResolver\\RequestMethod',
            ]);
        }
    }

    public function testValidationNotPerformedWhenPartialDenormalizationReturnsViolation()
    {
        $content = '{"password": "abc"}';
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', User::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('email: This value should be of type string.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type string.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testRequestPayloadWithManyInvalidItemsReportsTheFirstErrors()
    {
        $content = '{"users":['.implode(',', array_fill(0, 1000, '{}')).']}';
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer(null, null, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer, (new ValidatorBuilder())->getValidator());

        $argument = new ArgumentMetadata('invalid', UserList::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $validationFailedException = $e->getPrevious();
            $this->assertSame(422, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertCount(50, $validationFailedException->getViolations());
            $this->assertSame('users[0].email', $validationFailedException->getViolations()[0]->getPropertyPath());
            $this->assertSame('users[24].password', $validationFailedException->getViolations()[49]->getPropertyPath());
        }
    }

    public function testUnsupportedMedia()
    {
        $serializer = new Serializer();

        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('invalid', \stdClass::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'foo/bar'], 'foo-bar');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(415, $e->getStatusCode());
        }
    }

    public function testRequestContentValidationPassed()
    {
        $content = '{"price": 50}';
        $payload = new RequestPayload(50);
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    public function testRequestContentWithUntypedErrors(?array $types)
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('This value was of an unexpected type.');
        $serializer = $this->createStub(SerializerDenormalizer::class);

        if (null === $types) {
            $exception = new NotNormalizableValueException('Error with no types');
        } else {
            $exception = NotNormalizableValueException::createForUnexpectedDataType('Error with no types', '', []);
        }
        $serializer->method('deserialize')->willThrowException(new PartialDenormalizationException([], [$exception]));

        $resolver = new RequestPayloadValueResolver($serializer, (new ValidatorBuilder())->getValidator());
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"price": 50}');

        $arguments = $resolver->resolve($request, new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]));
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);
    }

    #[RequiresMethod(PartialDenormalizationException::class, 'getExtraAttributesError')]
    public function testExtraAttributesErrorsAreSurfacedAsViolations()
    {
        $serializer = $this->createStub(SerializerDenormalizer::class);
        $serializer->method('deserialize')->willThrowException(new PartialDenormalizationException([], [], [new ExtraAttributesException(['foo', 'bar'])]));

        $resolver = new RequestPayloadValueResolver($serializer, (new ValidatorBuilder())->getValidator());
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"foo": 1, "bar": 2}');
        $arguments = $resolver->resolve($request, new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]));
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $validationFailedException = $e->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $violations = $validationFailedException->getViolations();
            $this->assertCount(2, $violations);
            $this->assertSame('This attribute was not expected.', $violations[0]->getMessage());
            $this->assertSame('foo', $violations[0]->getPropertyPath());
            $this->assertSame('This attribute was not expected.', $violations[1]->getMessage());
            $this->assertSame('bar', $violations[1]->getPropertyPath());
        }
    }

    #[RequiresMethod(PartialDenormalizationException::class, 'getExtraAttributesError')]
    public function testManyExtraAttributesReportTheFirstOnes()
    {
        $content = '{"price":50,'.implode(',', array_map(static fn ($i) => \sprintf('"k%d":0', $i), range(1, 1000))).'}';
        $serializer = new Serializer([new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer, (new ValidatorBuilder())->getValidator());

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializationContext: ['allow_extra_attributes' => false, 'collect_extra_attributes_errors' => true]),
        ]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $violations = $e->getPrevious()->getViolations();
            $this->assertCount(50, $violations);
            $this->assertSame('k1', $violations[0]->getPropertyPath());
            $this->assertSame('k50', $violations[49]->getPropertyPath());
        }
    }

    public function testQueryStringValidationPassed()
    {
        $payload = new RequestPayload(50);
        $query = ['price' => '50'];

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'GET', $query);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    public function testQueryStringParameterTypeMismatch()
    {
        $query = ['price' => 'not a float'];

        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());
        $serializer = new Serializer([$normalizer], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);

        $request = Request::create('/', 'GET', $query);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('price: This value should be of type float.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type float.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testQueryStringKeyDeserializesJsonPayload()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('valid', NestedQueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(key: 'foo'),
        ]);

        $request = Request::create('/', 'GET', ['foo' => '{"poo":1}']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $resolved = $event->getArguments()[0];
        $this->assertInstanceOf(NestedQueryPayload::class, $resolved);
        $this->assertSame(1, $resolved->poo);
    }

    public function testQueryStringKeyJsonAndBracketNotationAreEquivalent()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('valid', NestedQueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(key: 'foo'),
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);

        $resolve = static function (array $query) use ($resolver, $argument, $kernel) {
            $request = Request::create('/', 'GET', $query);
            $event = new ControllerArgumentsEvent($kernel, static fn () => null, $resolver->resolve($request, $argument), $request, HttpKernelInterface::MAIN_REQUEST);
            $resolver->onKernelControllerArguments($event);

            return $event->getArguments();
        };

        $this->assertEquals($resolve(['foo' => ['poo' => '1']]), $resolve(['foo' => '{"poo":1}']));
    }

    public function testQueryStringKeyWithInvalidJson()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('valid', NestedQueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(key: 'foo'),
        ]);

        $request = Request::create('/', 'GET', ['foo' => '{"poo":1']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Query parameter "foo" contains invalid "json" data.');

        $resolver->onKernelControllerArguments($event);
    }

    public function testQueryStringWithoutKeyIgnoresJsonLookingValues()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())], ['json' => new JsonEncoder()]);
        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('valid', QueryPayloadWithStringProperty::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);

        $request = Request::create('/', 'GET', ['foo' => '{"poo":1}']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame('{"poo":1}', $event->getArguments()[0]->foo);
    }

    public function testRequestInputValidationPassed()
    {
        $input = ['price' => '50'];
        $payload = new RequestPayload(50);

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', $input);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    public function testRequestArrayDenormalization()
    {
        $input = [
            ['price' => '50'],
            ['price' => '23'],
        ];
        $payload = [
            new RequestPayload(50),
            new RequestPayload(23),
        ];

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', 'array', false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(type: RequestPayload::class),
        ]);
        $request = Request::create('/', 'POST', $input);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    #[TestWith(['application/json', 'null'])]
    #[TestWith(['application/json', '1'])]
    #[TestWith(['application/json', '"foo"'])]
    #[TestWith(['application/json', 'true'])]
    #[TestWith(['application/xml', '<response>foo</response>'])]
    public function testRequestArrayDenormalizationWithNonArrayPayload(string $contentType, string $content)
    {
        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder(), 'xml' => new XmlEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', 'array', false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(type: RequestPayload::class),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $validationFailedException = $e->getPrevious();
            $this->assertSame(422, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type array.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testRequestArrayDenormalizationWithoutSupportingDenormalizer()
    {
        $resolver = new RequestPayloadValueResolver(new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]));

        $argument = new ArgumentMetadata('prices', 'array', false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(type: RequestPayload::class),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '[{"price": 50}]');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('no supporting normalizer found');

        $resolver->onKernelControllerArguments($event);
    }

    public function testRequestInputTypeMismatch()
    {
        $input = ['price' => 'not a float'];

        $normalizer = new ObjectNormalizer(null, null, null, new ReflectionExtractor());
        $serializer = new Serializer([$normalizer], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);

        $request = Request::create('/', 'POST', $input);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('price: This value should be of type float.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type float.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testItThrowsOnMissingAttributeType()
    {
        $serializer = new Serializer();
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', 'array', false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST');
        $request->attributes->set('_controller', 'App\Controller\SomeController::someMethod');

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Please set the $type argument of the #[Symfony\Component\HttpKernel\Attribute\MapRequestPayload] attribute to the type of the objects in the expected array.');
        $resolver->resolve($request, $argument);
    }

    public function testItThrowsOnInvalidAttributeTypeUsage()
    {
        $serializer = new Serializer();
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', null, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(type: RequestPayload::class),
        ]);
        $request = Request::create('/', 'POST');
        $request->attributes->set('_controller', 'App\Controller\SomeController::someMethod');

        $this->expectException(NearMissValueResolverException::class);
        $this->expectExceptionMessage('Please set its type to "array" when using argument $type of #[Symfony\Component\HttpKernel\Attribute\MapRequestPayload].');
        $resolver->resolve($request, $argument);
    }

    public function testItThrowsOnVariadicArgument()
    {
        $serializer = new Serializer();
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('variadic', RequestPayload::class, true, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'POST');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Mapping variadic argument "$variadic" is not supported.');
        $resolver->resolve($request, $argument);
    }

    #[DataProvider('provideMatchedFormatContext')]
    public function testAcceptFormatPassed(mixed $acceptFormat, string $contentType, string $content)
    {
        $encoders = [new JsonEncoder(), new XmlEncoder(), new CsvEncoder([CsvEncoder::AS_COLLECTION_KEY => false])];
        $serializer = new Serializer([new ObjectNormalizer()], $encoders);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $content);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(acceptFormat: $acceptFormat),
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([new RequestPayload(50)], $event->getArguments());
    }

    public static function provideMatchedFormatContext(): iterable
    {
        yield 'configure with json as string, sends json' => [
            'acceptFormat' => 'json',
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with json as array, sends json' => [
            'acceptFormat' => ['json'],
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with xml as string, sends xml' => [
            'acceptFormat' => 'xml',
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with xml as array, sends xml' => [
            'acceptFormat' => ['xml'],
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with json or xml, sends json' => [
            'acceptFormat' => ['json', 'xml'],
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with json or xml, sends xml' => [
            'acceptFormat' => ['json', 'xml'],
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with no format, sends json' => [
            'acceptFormat' => null,
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with no format, sends xml' => [
            'acceptFormat' => null,
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with csv, sends csv' => [
            'acceptFormat' => 'csv',
            'contentType' => 'text/csv',
            'content' => "price\n50",
        ];

        yield 'configure with no format, sends jsonld without a decoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/ld+json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with no format, sends jsonapi without a decoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/vnd.api+json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with no format, sends a json variant with parameters' => [
            'acceptFormat' => null,
            'contentType' => 'application/ld+json; charset=utf-8; profile="urn:example+yaml"',
            'content' => '{"price": 50}',
        ];

        yield 'configure with no format, sends an xml variant without a decoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/hal+xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with no format, sends an xml variant with parameters' => [
            'acceptFormat' => null,
            'contentType' => 'application/atom+xml; charset=utf-8',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'configure with jsonapi, sends jsonapi without a decoder' => [
            'acceptFormat' => 'jsonapi',
            'contentType' => 'application/vnd.api+json',
            'content' => '{"price": 50}',
        ];

        yield 'configure with hal, sends an xml variant without a decoder' => [
            'acceptFormat' => 'hal',
            'contentType' => 'application/hal+xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];
    }

    #[DataProvider('providePayloadFormatsSupportedByTheSerializer')]
    public function testPayloadFormatSupportedByTheSerializerIsNotNormalized(string $format, string $contentType, string $content, ?string $acceptFormat, DecoderInterface $decoder)
    {
        $decoder = new class($format, $decoder) implements DecoderInterface {
            public function __construct(private string $format, private DecoderInterface $decoder)
            {
            }

            public function decode(string $data, string $format, array $context = []): mixed
            {
                $decoded = $this->decoder->decode($data, $format, $context);
                $decoded['price'] *= 21;

                return $decoded;
            }

            public function supportsDecoding(string $format): bool
            {
                return $this->format === $format;
            }
        };
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder(), new XmlEncoder(), $decoder]);
        $resolver = new RequestPayloadValueResolver($serializer);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $content);
        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [new MapRequestPayload(acceptFormat: $acceptFormat)]);
        $event = new ControllerArgumentsEvent($this->createStub(HttpKernelInterface::class), static function () {}, [...$resolver->resolve($request, $argument)], $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([new RequestPayload(1050)], $event->getArguments());
    }

    public static function providePayloadFormatsSupportedByTheSerializer(): iterable
    {
        yield 'jsonld' => ['jsonld', 'application/ld+json', '{"price": 50}', null, new JsonEncoder()];
        yield 'jsonapi' => ['jsonapi', 'application/vnd.api+json', '{"price": 50}', null, new JsonEncoder()];
        yield 'xml' => ['hal', 'application/hal+xml', '<request><price>50</price></request>', null, new XmlEncoder()];
        yield 'explicit format' => ['jsonld', 'application/ld+json', '{"price": 50}', 'jsonld', new JsonEncoder()];
        yield 'parameters' => ['jsonld', 'application/ld+json; charset=utf-8', '{"price": 50}', null, new JsonEncoder()];
    }

    #[DataProvider('provideMismatchedFormatContext')]
    public function testAcceptFormatNotPassed(mixed $acceptFormat, string $contentType, string $content, string $expectedExceptionMessage)
    {
        $encoders = [new JsonEncoder(), new XmlEncoder(), new CsvEncoder([CsvEncoder::AS_COLLECTION_KEY => false])];
        $serializer = new Serializer([new ObjectNormalizer()], $encoders);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $content);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(acceptFormat: $acceptFormat),
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(415, $e->getStatusCode());
            $this->assertSame($expectedExceptionMessage, $e->getMessage());
        }
    }

    public static function provideMismatchedFormatContext(): iterable
    {
        yield 'configure with json as string, sends xml' => [
            'acceptFormat' => 'json',
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
            'expectedExceptionMessage' => 'Unsupported format, expects "json", but "xml" given.',
        ];

        yield 'configure with json as array, sends xml' => [
            'acceptFormat' => ['json'],
            'contentType' => 'application/xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
            'expectedExceptionMessage' => 'Unsupported format, expects "json", but "xml" given.',
        ];

        yield 'configure with xml as string, sends json' => [
            'acceptFormat' => 'xml',
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
            'expectedExceptionMessage' => 'Unsupported format, expects "xml", but "json" given.',
        ];

        yield 'configure with xml as array, sends json' => [
            'acceptFormat' => ['xml'],
            'contentType' => 'application/json',
            'content' => '{"price": 50}',
            'expectedExceptionMessage' => 'Unsupported format, expects "xml", but "json" given.',
        ];

        yield 'configure with json or xml, sends jsonld' => [
            'acceptFormat' => ['json', 'xml'],
            'contentType' => 'application/ld+json',
            'content' => '{"@context": "https://schema.org", "@type": "FakeType", "price": 50}',
            'expectedExceptionMessage' => 'Unsupported format, expects "json", "xml", but "jsonld" given.',
        ];

        yield 'configure with no format, sends yaml' => [
            'acceptFormat' => null,
            'contentType' => 'application/x-yaml',
            'content' => 'price: 50',
            'expectedExceptionMessage' => 'Unsupported format, "yaml" must be explicitly listed in "acceptFormat".',
        ];

        yield 'configure with no format, sends a +yaml media type' => [
            'acceptFormat' => null,
            'contentType' => 'application/vnd.example+yaml',
            'content' => 'price: 50',
            'expectedExceptionMessage' => 'Unsupported format, "yaml" must be explicitly listed in "acceptFormat".',
        ];

        yield 'configure with no format, sends csv' => [
            'acceptFormat' => null,
            'contentType' => 'text/csv',
            'content' => "price\n50",
            'expectedExceptionMessage' => 'Unsupported format, "csv" must be explicitly listed in "acceptFormat".',
        ];

        yield 'configure with no format, sends plain text' => [
            'acceptFormat' => null,
            'contentType' => 'text/plain',
            'content' => 'price: 50',
            'expectedExceptionMessage' => 'Unsupported format, "txt" must be explicitly listed in "acceptFormat".',
        ];

        yield 'configure with xml, sends an xml variant' => [
            'acceptFormat' => 'xml',
            'contentType' => 'application/hal+xml',
            'content' => '<request><price>50</price></request>',
            'expectedExceptionMessage' => 'Unsupported format, expects "xml", but "hal" given.',
        ];

        yield 'configure with no format, sends yaml with a json suffix in a parameter' => [
            'acceptFormat' => null,
            'contentType' => 'application/x-yaml; profile=+json',
            'content' => 'price: 50',
            'expectedExceptionMessage' => 'Unsupported format, "yaml" must be explicitly listed in "acceptFormat".',
        ];

        yield 'configure with no format, sends plain text with an xml suffix in a parameter' => [
            'acceptFormat' => null,
            'contentType' => 'text/plain; profile=+xml',
            'content' => 'price: 50',
            'expectedExceptionMessage' => 'Unsupported format, "txt" must be explicitly listed in "acceptFormat".',
        ];
    }

    #[DataProvider('provideStructuredSuffixContext')]
    public function testPayloadWithStructuredSuffixMediaTypeUsesSuffixFormat(mixed $acceptFormat, string $contentType, string $content)
    {
        $encoders = ['json' => new JsonEncoder(), 'xml' => new XmlEncoder()];
        $serializer = new Serializer([new ObjectNormalizer()], $encoders);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $content);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(acceptFormat: $acceptFormat),
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([new RequestPayload(50)], $event->getArguments());
    }

    public static function provideStructuredSuffixContext(): iterable
    {
        yield 'registered +json alias uses the json encoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/vnd.api+json',
            'content' => '{"price": 50}',
        ];

        yield 'unregistered +json media type uses the json encoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/vnd.acme.error+json',
            'content' => '{"price": 50}',
        ];

        yield 'registered +xml alias uses the xml encoder' => [
            'acceptFormat' => null,
            'contentType' => 'application/hal+xml',
            'content' => '<?xml version="1.0"?><request><price>50</price></request>',
        ];

        yield 'acceptFormat matches the alias before normalization' => [
            'acceptFormat' => 'jsonapi',
            'contentType' => 'application/vnd.api+json',
            'content' => '{"price": 50}',
        ];
    }

    #[DataProvider('provideValidationGroupsOnManyTypes')]
    public function testValidationGroupsPassed(string $method, ValueResolver $attribute)
    {
        $input = ['price' => '50', 'title' => 'A long title, so the validation passes'];

        $payload = new RequestPayload(50);
        $payload->title = 'A long title, so the validation passes';

        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->enableAttributeMapping()->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $request = Request::create('/', $method, $input);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            $attribute::class => $attribute,
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    #[DataProvider('provideValidationGroupsOnManyTypes')]
    public function testValidationGroupsNotPassed(string $method, ValueResolver $attribute)
    {
        $input = ['price' => '50', 'title' => 'Too short'];

        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->enableAttributeMapping()->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('valid', RequestPayload::class, false, false, null, false, [
            $attribute::class => $attribute,
        ]);
        $request = Request::create('/', $method, $input);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('title: This value is too short. It should have 10 characters or more.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('title', $validationFailedException->getViolations()[0]->getPropertyPath());
            $this->assertSame('This value is too short. It should have 10 characters or more.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public static function provideValidationGroupsOnManyTypes(): iterable
    {
        yield 'request payload with validation group as string' => [
            'POST',
            new MapRequestPayload(validationGroups: 'strict'),
        ];

        yield 'request payload with validation group as array' => [
            'POST',
            new MapRequestPayload(validationGroups: ['strict']),
        ];

        yield 'request payload with validation group as GroupSequence' => [
            'POST',
            new MapRequestPayload(validationGroups: new Assert\GroupSequence(['strict'])),
        ];

        yield 'query with validation group as string' => [
            'GET',
            new MapQueryString(validationGroups: 'strict'),
        ];

        yield 'query with validation group as array' => [
            'GET',
            new MapQueryString(validationGroups: ['strict']),
        ];

        yield 'query with validation group as GroupSequence' => [
            'GET',
            new MapQueryString(validationGroups: new Assert\GroupSequence(['strict'])),
        ];
    }

    public function testQueryValidationErrorCustomStatusCode()
    {
        $serializer = new Serializer([new ObjectNormalizer()], []);

        $validator = $this->createMock(ValidatorInterface::class);

        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList([new ConstraintViolation('Page is invalid', null, [], '', null, '')]));

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('page', QueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(validationFailedStatusCode: 400),
        ]);
        $request = Request::create('/?page=123');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('Page is invalid', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertSame(400, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('Page is invalid', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    public function testRequestPayloadValidationErrorCustomStatusCode()
    {
        $content = '{"price": 50, "title": ["not a string"]}';
        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('invalid', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(validationFailedStatusCode: 400),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame('title: This value should be of type string.', $e->getMessage());
            $validationFailedException = $e->getPrevious();
            $this->assertSame(400, $e->getStatusCode());
            $this->assertInstanceOf(ValidationFailedException::class, $validationFailedException);
            $this->assertSame('This value should be of type string.', $validationFailedException->getViolations()[0]->getMessage());
        }
    }

    #[DataProvider('provideBoolArgument')]
    public function testBoolArgumentInQueryString(mixed $expectedValue, ?string $parameterValue)
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('filtered', ObjectWithBoolArgument::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(),
        ]);
        $request = Request::create('/', 'GET', ['value' => $parameterValue]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame($expectedValue, $event->getArguments()[0]->value);
    }

    #[DataProvider('provideBoolArgument')]
    public function testBoolArgumentInBody(mixed $expectedValue, ?string $parameterValue)
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('filtered', ObjectWithBoolArgument::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['value' => $parameterValue], [], [], ['CONTENT_TYPE' => 'multipart/form-data']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame($expectedValue, $event->getArguments()[0]->value);
    }

    public static function provideBoolArgument()
    {
        yield 'default value' => [null, null];
        yield '"0"' => [false, '0'];
        yield '"false"' => [false, 'false'];
        yield '"no"' => [false, 'no'];
        yield '"off"' => [false, 'off'];
        yield '"1"' => [true, '1'];
        yield '"true"' => [true, 'true'];
        yield '"yes"' => [true, 'yes'];
        yield '"on"' => [true, 'on'];
    }

    /**
     * Boolean filtering must be disabled for content types other than form data.
     */
    public function testBoolArgumentInJsonBody()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('filtered', ObjectWithBoolArgument::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['value' => 'off'], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertTrue($event->getArguments()[0]->value);
    }

    public function testConfigKeyForQueryString()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = (new ValidatorBuilder())->getValidator();
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('filtered', QueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(key: 'value'),
        ]);
        $request = Request::create('/', 'GET', ['value' => ['page' => 1.0]]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertInstanceOf(QueryPayload::class, $event->getArguments()[0]);
        $this->assertSame(1.0, $event->getArguments()[0]->page);
    }

    public function testMapRequestPayloadVariadic()
    {
        $input = [
            ['price' => '50'],
            ['price' => '23'],
        ];
        $payload = [
            new RequestPayload(50),
            new RequestPayload(23),
        ];

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', RequestPayload::class, true, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', $input);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals($payload, $event->getArguments());
    }

    public function testMapRequestPayloadVariadicJson()
    {
        $payload = [
            new RequestPayload(50),
            new RequestPayload(23),
        ];

        $serializer = new Serializer([new ArrayDenormalizer(), new ObjectNormalizer()], ['json' => new JsonEncoder()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('prices', RequestPayload::class, true, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '[{"price": 50}, {"price": 23}]');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals($payload, $event->getArguments());
    }

    public function testMapRequestPayloadWithUploadedFiles()
    {
        $image = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');
        $input = ['price' => '50'];
        $files = ['image' => $image];
        $payload = new RequestPayloadWithFile(50);
        $payload->image = $image;

        $serializer = new Serializer([new ObjectNormalizer()]);

        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFile::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', $input, [], $files);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $argument = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $argument, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertEquals([$payload], $event->getArguments());
    }

    public function testMapRequestPayloadWithUploadedFileConvertsScalars()
    {
        $image = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');

        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFileAndScalars::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['skuNumber' => '42', 'published' => 'true'], [], ['image' => $image]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertSame(42, $payload->skuNumber);
        $this->assertTrue($payload->published);
    }

    public function testMapRequestPayloadGivesUploadedFilesToPropertiesTypedForFiles()
    {
        $avatar = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'avatar.txt');
        $document = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'document.txt');
        $attachment = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'attachment.txt');
        $image1 = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'image1.txt');
        $image2 = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-big.txt', 'image2.txt');
        $profileAvatar = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-big.txt', 'profile.txt');
        $cover = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-big.txt', 'cover.txt');

        $resolver = new RequestPayloadValueResolver(self::createSerializerWithUploadedFiles(new CamelCaseToSnakeCaseNameConverter()), $this->createStub(ValidatorInterface::class));

        $argument = new ArgumentMetadata('data', RequestPayloadWithTypedUploads::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['title' => 'Lyon', 'profile' => ['name' => 'Lyon']], [], [
            'avatar' => $avatar,
            'document' => $document,
            'attachment' => $attachment,
            'images' => [$image1, $image2],
            'profile' => ['avatar' => $profileAvatar],
            'cover_image' => $cover,
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $resolver->resolve($request, $argument), $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertSame('Lyon', $payload->title);
        $this->assertSame($avatar, $payload->avatar);
        $this->assertSame($document, $payload->document);
        $this->assertSame($attachment, $payload->attachment);
        $this->assertSame([$image1, $image2], $payload->images);
        $this->assertSame('Lyon', $payload->profile->name);
        $this->assertSame($profileAvatar, $payload->profile->avatar);
        $this->assertSame($cover, $payload->coverImage);
    }

    public function testMapRequestPayloadDoesNotGiveUploadedFilesToPropertiesNotTypedForFiles()
    {
        $file = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');

        $resolver = new RequestPayloadValueResolver(self::createSerializerWithUploadedFiles(), $this->createStub(ValidatorInterface::class));

        $argument = new ArgumentMetadata('data', RequestPayloadWithLooseUploads::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['title' => 'Lyon'], [], [
            'nickname' => $file,
            'untyped' => $file,
            'tags' => [$file],
            'anything' => $file,
        ]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $resolver->resolve($request, $argument), $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertSame('Lyon', $payload->title);
        foreach ([$payload->nickname, $payload->untyped, $payload->tags[0], $payload->anything] as $value) {
            $this->assertNotInstanceOf(\SplFileInfo::class, $value);
            $this->assertNotInstanceOf(\Stringable::class, $value);
        }

        $normalized = (new Serializer([new ObjectNormalizer()]))->normalize($payload);
        $this->assertStringNotContainsString('file-small.txt', json_encode($normalized));
    }

    #[TestWith(['title'])]
    #[TestWith(['label'])]
    #[TestWith(['scan'])]
    public function testMapRequestPayloadRefusesUploadedFilesForOtherTypes(string $field)
    {
        $file = new UploadedFile(self::FIXTURES_BASE_PATH.'/file-small.txt', 'file-small.txt');

        $validator = (new ValidatorBuilder())->enableAttributeMapping()->getValidator();
        $resolver = new RequestPayloadValueResolver(self::createSerializerWithUploadedFiles(), $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithLooseUploads::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['nickname' => 'Lyon'] + ('title' === $field ? [] : ['title' => 'Lyon']), [], [$field => $file]);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $resolver->resolve($request, $argument), $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            $resolver->onKernelControllerArguments($event);
            $this->fail(\sprintf('Expected "%s" to be thrown.', HttpException::class));
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringNotContainsString(self::FIXTURES_BASE_PATH, $e->getMessage());

            $violations = $e->getPrevious()->getViolations();
            $this->assertCount(1, $violations);
            $this->assertSame($field, $violations[0]->getPropertyPath());
            $this->assertStringContainsString('This value should be of type', $violations[0]->getMessage());
            $this->assertStringNotContainsString(self::FIXTURES_BASE_PATH, json_encode($violations[0]->getParameters()));
        }
    }

    public function testMapRequestPayloadWithoutUploadedFileConvertsScalars()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());
        $resolver = new RequestPayloadValueResolver($serializer, $validator);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFileAndScalars::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = Request::create('/', 'POST', ['skuNumber' => '42', 'published' => 'true']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static function () {}, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertSame(42, $payload->skuNumber);
        $this->assertTrue($payload->published);
    }

    private static function createSerializerWithUploadedFiles(?CamelCaseToSnakeCaseNameConverter $nameConverter = null): Serializer
    {
        $propertyInfo = new PropertyInfoExtractor([], [new PhpStanExtractor(), new ReflectionExtractor()]);

        return new Serializer([new UploadedFileDenormalizer(), new ArrayDenormalizer(), new ObjectNormalizer(null, $nameConverter, null, $propertyInfo)]);
    }

    public function testExpressionAsValidationGroup()
    {
        $content = '{"price": 24}';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with(new RequestPayload(24.0), null, 'foo');

        $resolver = new RequestPayloadValueResolver($serializer, $validator, expressionLanguage: new ExpressionLanguage());

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(validationGroups: new Expression('args["foo"]')),
        ]);

        $request = Request::create('/{foo}/{bar}/{baz}', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $arguments = (array) $resolver->resolve($request, $argument);
        array_unshift($arguments, 'foo', 15, 1.23);

        $kernel = $this->createStub(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [new BasicTypesController(), 'action'], $request, HttpKernelInterface::MAIN_REQUEST);

        $event = new ControllerArgumentsEvent($kernel, $controllerEvent, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);
    }

    public function testExpressionAsValidationGroupCanUseController()
    {
        $content = '{"price": 24}';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with(new RequestPayload(24.0), null, 'foo');

        $resolver = new RequestPayloadValueResolver($serializer, $validator, expressionLanguage: new ExpressionLanguage());

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(validationGroups: new Expression('this ? args["foo"] : "bar"')),
        ]);

        $request = Request::create('/{foo}/{bar}/{baz}', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $arguments = (array) $resolver->resolve($request, $argument);
        array_unshift($arguments, 'foo', 15, 1.23);

        $kernel = $this->createStub(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [new BasicTypesController(), 'action'], $request, HttpKernelInterface::MAIN_REQUEST);

        $event = new ControllerArgumentsEvent($kernel, $controllerEvent, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);
    }

    public function testClosureAsValidationGroup()
    {
        $content = '{"price": 24}';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with(new RequestPayload(24.0), null, 'foo');

        $resolver = new RequestPayloadValueResolver($serializer, $validator, expressionLanguage: new ExpressionLanguage());

        $asserted = false;
        $self = $this;

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(validationGroups: static function (array $args, Request $request, ?object $controller) use (&$asserted, $self): string {
                $self->assertInstanceOf(BasicTypesController::class, $controller);
                $asserted = true;

                return $args['foo'];
            }),
        ]);

        $request = Request::create('/{foo}/{bar}/{baz}', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $arguments = (array) $resolver->resolve($request, $argument);
        array_unshift($arguments, 'foo', 15, 1.23);

        $kernel = $this->createStub(HttpKernelInterface::class);

        $controllerEvent = new ControllerEvent($kernel, [new BasicTypesController(), 'action'], $request, HttpKernelInterface::MAIN_REQUEST);

        $event = new ControllerArgumentsEvent($kernel, $controllerEvent, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertTrue($asserted);
    }

    public function testExpressionAsValidationGroupForQueryString()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->once())
            ->method('validate')
            ->with(new QueryPayload(1.0), null, 'foo')
            ->willReturn(new ConstraintViolationList());

        $resolver = new RequestPayloadValueResolver($serializer, $validator, expressionLanguage: new ExpressionLanguage());

        $argument = new ArgumentMetadata('payload', QueryPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(validationGroups: new Expression('args["foo"]')),
        ]);

        $request = Request::create('/', 'GET', ['page' => 1.0]);

        $arguments = (array) $resolver->resolve($request, $argument);
        array_unshift($arguments, 'foo', 15, 1.23);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $controllerEvent = new ControllerEvent($kernel, [new BasicTypesController(), 'action'], $request, HttpKernelInterface::MAIN_REQUEST);
        $event = new ControllerArgumentsEvent($kernel, $controllerEvent, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);
    }

    public function testNestedExpressionsInValidationGroupsAreNotSupported()
    {
        $content = '{"price": 24}';

        $serializer = new Serializer([new ObjectNormalizer()], ['json' => new JsonEncoder()]);
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->expects($this->never())
            ->method('validate');

        $resolver = new RequestPayloadValueResolver($serializer, $validator, expressionLanguage: new ExpressionLanguage());

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(validationGroups: ['foo', new Expression('args["foo"]')]),
        ]);

        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);
        $arguments = (array) $resolver->resolve($request, $argument);
        array_unshift($arguments, 'foo', 15, 1.23);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $controllerEvent = new ControllerEvent($kernel, [new BasicTypesController(), 'action'], $request, HttpKernelInterface::MAIN_REQUEST);
        $event = new ControllerArgumentsEvent($kernel, $controllerEvent, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\LogicException::class);

        $resolver->onKernelControllerArguments($event);
    }

    public function testMapRequestPayloadWithPreParsedJsonIntCoercesToFloat()
    {
        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, new ReflectionExtractor())],
            ['json' => new JsonEncoder()]
        );

        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = new Request([], ['price' => 0], [], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        /** @var RequestPayload $payload */
        [$payload] = $event->getArguments();
        $this->assertInstanceOf(RequestPayload::class, $payload);
        $this->assertSame(0.0, $payload->price);
    }

    public function testMapRequestPayloadWithFormDataCoercesStringToBool()
    {
        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, new ReflectionExtractor())],
            []
        );

        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('payload', FormPayloadWithBool::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = new Request([], ['active' => '0'], [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        /** @var FormPayloadWithBool $payload */
        [$payload] = $event->getArguments();
        $this->assertInstanceOf(FormPayloadWithBool::class, $payload);
        $this->assertFalse($payload->active);
    }

    public function testMapRequestPayloadWithEmptyFileInputConvertsScalars()
    {
        $serializer = new Serializer([new ObjectNormalizer(null, null, null, new ReflectionExtractor())]);
        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('data', RequestPayloadWithFileAndScalars::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $emptyFileInput = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0];
        $request = Request::create('/', 'POST', ['skuNumber' => '42', 'published' => 'true'], [], ['image' => $emptyFileInput], ['CONTENT_TYPE' => 'multipart/form-data; boundary=foo']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $payload = $event->getArguments()[0];
        $this->assertNull($payload->image);
        $this->assertSame(42, $payload->skuNumber);
        $this->assertTrue($payload->published);
    }

    public function testMapRequestPayloadWithJsonContentTypeStringValuesCoercesToBool()
    {
        $serializer = new Serializer(
            [new ObjectNormalizer(null, null, null, new ReflectionExtractor())],
            []
        );

        $resolver = new RequestPayloadValueResolver($serializer);

        $argument = new ArgumentMetadata('payload', FormPayloadWithBool::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(),
        ]);
        $request = new Request([], ['active' => '0'], [], [], [], ['CONTENT_TYPE' => 'application/json']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        /** @var FormPayloadWithBool $payload */
        [$payload] = $event->getArguments();
        $this->assertInstanceOf(FormPayloadWithBool::class, $payload);
        $this->assertFalse($payload->active);
    }

    public function testMapRequestPayloadWithNamedSerializer()
    {
        $defaultSerializer = new Serializer([new RequestPayloadDenormalizer(new RequestPayload(10))], ['json' => new JsonEncoder()]);
        $apiSerializer = new Serializer([new RequestPayloadDenormalizer($expected = new RequestPayload(15))], ['json' => new JsonEncoder()]);

        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $apiSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializer: 'api'),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"price":15}');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$expected], $event->getArguments());
    }

    public function testMapRequestPayloadFormDataWithNamedSerializer()
    {
        $defaultSerializer = new Serializer([new RequestPayloadDenormalizer(new RequestPayload(10))]);
        $apiSerializer = new Serializer([new RequestPayloadDenormalizer($expected = new RequestPayload(15))]);

        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $apiSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializer: 'api'),
        ]);
        $request = Request::create('/', 'POST', ['price' => '15'], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$expected], $event->getArguments());
    }

    public function testMapRequestPayloadChecksFormatSupportOnNamedSerializer()
    {
        $customEncoder = new class extends JsonEncoder {
            public function supportsDecoding(string $format): bool
            {
                return 'problem' === $format;
            }
        };

        $defaultSerializer = new Serializer([new RequestPayloadDenormalizer(new RequestPayload(10))], ['json' => new JsonEncoder()]);
        $apiSerializer = new Serializer([new RequestPayloadDenormalizer($expected = new RequestPayload(15))], ['problem' => $customEncoder]);

        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $apiSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, false, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializer: 'api'),
        ]);
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/problem+json'], '{"price":15}');
        $request->setFormat('problem', 'application/problem+json');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$expected], $event->getArguments());
    }

    public function testMapQueryStringWithNamedSerializer()
    {
        $defaultSerializer = new Serializer([new RequestPayloadDenormalizer(new RequestPayload(10))], ['csv' => new CsvEncoder()]);
        $apiSerializer = new Serializer([new RequestPayloadDenormalizer($expected = new RequestPayload(15))], ['csv' => new CsvEncoder()]);

        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $apiSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('query', RequestPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(serializer: 'api'),
        ]);
        $request = Request::create('/', 'GET', ['price' => '15']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$expected], $event->getArguments());
    }

    public function testMapQueryStringKeyJsonWithNamedSerializer()
    {
        $defaultSerializer = new Serializer([new RequestPayloadDenormalizer(new RequestPayload(10))], ['json' => new JsonEncoder()]);
        $apiSerializer = new Serializer([new RequestPayloadDenormalizer($expected = new RequestPayload(15))], ['json' => new JsonEncoder()]);

        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $apiSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('query', RequestPayload::class, false, false, null, false, [
            MapQueryString::class => new MapQueryString(key: 'filter', serializer: 'api'),
        ]);
        $request = Request::create('/', 'GET', ['filter' => '{"price":15}']);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $resolver->onKernelControllerArguments($event);

        $this->assertSame([$expected], $event->getArguments());
    }

    public function testMapRequestPayloadWithUnknownNamedSerializer()
    {
        $defaultSerializer = new Serializer();
        $serializers = new ServiceLocator([
            'default' => static fn () => $defaultSerializer,
            'api' => static fn () => $defaultSerializer,
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, true, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializer: 'unknown'),
        ]);
        $request = Request::create('/', 'POST');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Serializer "unknown" does not exist. Did you forget to configure it? Available serializers: "default", "api".');

        $resolver->onKernelControllerArguments($event);
    }

    public function testMapRequestPayloadWithInvalidNamedSerializer()
    {
        $defaultSerializer = new Serializer();
        $serializers = new ServiceLocator([
            'invalid' => static fn () => new \stdClass(),
        ]);

        $resolver = new RequestPayloadValueResolver($defaultSerializer, null, null, 'validators', null, $serializers);

        $argument = new ArgumentMetadata('payload', RequestPayload::class, false, true, null, false, [
            MapRequestPayload::class => new MapRequestPayload(serializer: 'invalid'),
        ]);
        $request = Request::create('/', 'POST');

        $kernel = $this->createStub(HttpKernelInterface::class);
        $arguments = $resolver->resolve($request, $argument);
        $event = new ControllerArgumentsEvent($kernel, static fn () => null, $arguments, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Serializer "invalid" must implement both "Symfony\Component\Serializer\SerializerInterface" and "Symfony\Component\Serializer\Normalizer\DenormalizerInterface", "stdClass" given.');

        $resolver->onKernelControllerArguments($event);
    }
}

class RequestPayload
{
    #[Assert\Length(min: 10, groups: ['strict'])]
    public string $title;

    public function __construct(public readonly float $price)
    {
    }
}

class RequestPayloadWithFile extends RequestPayload
{
    public ?UploadedFile $image = null;
}

class RequestPayloadWithTypedUploads
{
    public string $title = '';
    public ?\SplFileInfo $document = null;
    public ?File $attachment = null;
    /** @var list<UploadedFile> */
    public array $images = [];
    public ?RequestPayloadProfile $profile = null;
    public ?UploadedFile $coverImage = null;

    public function __construct(
        public ?UploadedFile $avatar = null,
    ) {
    }
}

class RequestPayloadProfile
{
    public string $name = '';
    public ?UploadedFile $avatar = null;
}

class RequestPayloadWithLooseUploads
{
    public string $title = '';
    public mixed $nickname = null;
    public $untyped;
    public array $tags = [];
    public ?object $anything = null;
    #[Assert\Length(max: 3)]
    public mixed $label = null;
    public ?\SplFileObject $scan = null;
}

class RequestPayloadWithFileAndScalars
{
    public ?UploadedFile $image = null;
    public int $skuNumber = 0;
    public bool $published = false;
}

interface SerializerDenormalizer extends SerializerInterface, DenormalizerInterface
{
}

class QueryPayload
{
    public function __construct(public readonly float $page)
    {
    }
}

class NestedQueryPayload
{
    public function __construct(public readonly int $poo)
    {
    }
}

class QueryPayloadWithStringProperty
{
    public function __construct(public readonly string $foo)
    {
    }
}

class User
{
    public function __construct(
        #[Assert\NotBlank, Assert\Email]
        private string $email,
        #[Assert\NotBlank]
        private string $password,
    ) {
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->password;
    }
}

class UserList
{
    public array $users = [];

    public function addUser(User $user): void
    {
        $this->users[] = $user;
    }

    public function removeUser(User $user): void
    {
    }
}

class RequestPayloadWithBackedEnum
{
    public function __construct(public readonly RequestMethod $method)
    {
    }
}

enum RequestMethod: string
{
    case GET = 'GET';
    case POST = 'POST';
}

class ObjectWithBoolArgument
{
    public function __construct(public readonly ?bool $value = null)
    {
    }
}

class FormPayloadWithBool
{
    public function __construct(public readonly bool $active)
    {
    }
}

class RequestPayloadDenormalizer implements DenormalizerInterface
{
    public function __construct(private RequestPayload $payload)
    {
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        return $this->payload;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return RequestPayload::class === $type;
    }

    public function getSupportedTypes(?string $format = null): array
    {
        return [RequestPayload::class => true];
    }
}
