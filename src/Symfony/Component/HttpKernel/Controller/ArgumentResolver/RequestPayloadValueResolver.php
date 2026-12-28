<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Exception\InvalidArgumentException as SerializerInvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Exception\UnexpectedPropertyException;
use Symfony\Component\Serializer\Exception\UnsupportedFormatException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @author Konstantin Myakshin <molodchick@gmail.com>
 *
 * @psalm-type GroupResolver = \Closure(array<string, mixed>, Request, ?object):string|GroupSequence|array<string>
 *
 * @final
 */
class RequestPayloadValueResolver implements ValueResolverInterface, EventSubscriberInterface
{
    /**
     * @see DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS
     */
    private const CONTEXT_DENORMALIZE = [
        'collect_denormalization_errors' => true,
        '_max_collected_denormalization_errors' => 50,
    ];

    /**
     * @see DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS
     */
    private const CONTEXT_DESERIALIZE = [
        'collect_denormalization_errors' => true,
        '_max_collected_denormalization_errors' => 50,
    ];

    /**
     * @param ContainerInterface|null $serializers A service locator of named serializers keyed by name
     */
    public function __construct(
        private readonly SerializerInterface&DenormalizerInterface $serializer,
        private readonly ?ValidatorInterface $validator = null,
        private readonly ?TranslatorInterface $translator = null,
        private string $translationDomain = 'validators',
        private ?ExpressionLanguage $expressionLanguage = null,
        private readonly ?ContainerInterface $serializers = null,
    ) {
    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $attribute = $argument->getAttributesOfType(MapQueryString::class, ArgumentMetadata::IS_INSTANCEOF)[0]
            ?? $argument->getAttributesOfType(MapRequestPayload::class, ArgumentMetadata::IS_INSTANCEOF)[0]
            ?? $argument->getAttributesOfType(MapUploadedFile::class, ArgumentMetadata::IS_INSTANCEOF)[0]
            ?? null;

        if (!$attribute) {
            return [];
        }

        if ($attribute instanceof MapQueryString && $argument->isVariadic()) {
            throw new \LogicException(\sprintf('Mapping variadic argument "$%s" is not supported.', $argument->getName()));
        }

        if ($attribute instanceof MapRequestPayload) {
            if ('array' === $argument->getType()) {
                if (!$attribute->type) {
                    throw new NearMissValueResolverException(\sprintf('Please set the $type argument of the #[%s] attribute to the type of the objects in the expected array.', MapRequestPayload::class));
                }
            } elseif ($attribute->type && !$argument->isVariadic()) {
                throw new NearMissValueResolverException(\sprintf('Please set its type to "array" when using argument $type of #[%s].', MapRequestPayload::class));
            }
        }

        $attribute->metadata = $argument;

        return [$attribute];
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $arguments = $event->getArguments();

        foreach ($arguments as $i => $argument) {
            if ($argument instanceof MapQueryString) {
                $payloadMapper = $this->mapQueryString(...);
                $validationFailedCode = $argument->validationFailedStatusCode;
            } elseif ($argument instanceof MapRequestPayload) {
                $payloadMapper = $this->mapRequestPayload(...);
                $validationFailedCode = $argument->validationFailedStatusCode;
            } elseif ($argument instanceof MapUploadedFile) {
                $payloadMapper = $this->mapUploadedFile(...);
                $validationFailedCode = $argument->validationFailedStatusCode;
            } else {
                continue;
            }
            $request = $event->getRequest();

            if (!$argument->metadata->getType()) {
                throw new \LogicException(\sprintf('Could not resolve the "$%s" controller argument: argument should be typed.', $argument->metadata->getName()));
            }

            if ($this->validator) {
                $violations = new ConstraintViolationList();
                try {
                    $payload = $payloadMapper($request, $argument->metadata, $argument);
                } catch (PartialDenormalizationException $e) {
                    $trans = $this->translator ? $this->translator->trans(...) : static fn ($m, $p) => strtr($m, $p);
                    $errors = method_exists($e, 'getNotNormalizableValueErrors') ? $e->getNotNormalizableValueErrors() : $e->getErrors();
                    foreach ($errors as $error) {
                        $parameters = [];
                        $template = 'This value was of an unexpected type.';
                        if ($expectedTypes = $error->getExpectedTypes()) {
                            $template = 'This value should be of type {{ type }}.';
                            $parameters['{{ type }}'] = implode('|', $expectedTypes);
                        }
                        if ($error->canUseMessageForUser()) {
                            $parameters['hint'] = $error->getMessage();
                        }
                        $message = $trans($template, $parameters, $this->translationDomain);
                        $violations->add(new ConstraintViolation($message, $template, $parameters, null, $error->getPath(), null));
                    }
                    if (null !== $extraAttributesError = method_exists($e, 'getExtraAttributesError') ? $e->getExtraAttributesError() : null) {
                        $template = 'This attribute was not expected.';
                        foreach ($extraAttributesError->getExtraAttributes() as $extraAttribute) {
                            if (\count($violations) >= self::CONTEXT_DENORMALIZE['_max_collected_denormalization_errors']) {
                                break;
                            }

                            $message = $trans($template, [], $this->translationDomain);
                            $violations->add(new ConstraintViolation($message, $template, [], null, $extraAttribute, null));
                        }
                    }
                    $payload = $e->getData();
                } catch (SerializerInvalidArgumentException $e) {
                    $violations->add(new ConstraintViolation($e->getMessage(), $e->getMessage(), [], null, '', null));
                    $payload = null;
                }

                if (null !== $payload && !\count($violations)) {
                    $constraints = $argument->constraints ?? null;
                    if (\is_array($payload) && !empty($constraints) && !$constraints instanceof Assert\All) {
                        $constraints = new Assert\All($constraints);
                    }
                    $groups = $this->resolveValidationGroups($argument->validationGroups ?? null, $event);

                    if ($argument instanceof MapUploadedFile) {
                        $violations->addAll($this->validator->startContext()->atPath($argument->metadata->getName())->validate($payload, $constraints, $groups)->getViolations());
                    } else {
                        $violations->addAll($this->validator->validate($payload, $constraints, $groups));
                    }
                }

                if (\count($violations)) {
                    throw HttpException::fromStatusCode($validationFailedCode, implode("\n", \array_map(static fn (ConstraintViolationInterface $e) => ('' !== $path = $e->getPropertyPath()) ? \sprintf('%s: %s', $path, $e->getMessage()) : $e->getMessage(), iterator_to_array($violations))), new ValidationFailedException($payload, $violations));
                }
            } else {
                try {
                    $payload = $payloadMapper($request, $argument->metadata, $argument);
                } catch (PartialDenormalizationException $e) {
                    $errors = method_exists($e, 'getNotNormalizableValueErrors') ? $e->getNotNormalizableValueErrors() : $e->getErrors();
                    throw HttpException::fromStatusCode($validationFailedCode, implode("\n", \array_map(static fn ($e) => $e->getMessage(), $errors)), $e);
                } catch (SerializerInvalidArgumentException $e) {
                    throw HttpException::fromStatusCode($validationFailedCode, $e->getMessage(), $e);
                }
            }

            if ($argument->metadata->isVariadic()) {
                array_splice($arguments, $i, 1, $payload ?? []);
                continue;
            }

            if (null === $payload) {
                $payload = match (true) {
                    $argument->metadata->hasDefaultValue() => $argument->metadata->getDefaultValue(),
                    $argument->metadata->isNullable() => null,
                    default => throw HttpException::fromStatusCode($validationFailedCode),
                };
            }

            $arguments[$i] = $payload;
        }

        $event->setArguments($arguments);
    }

    public static function getSubscribedEvents(): array
    {
        // gate attributes such as #[IsGranted] must be handled before the payload is mapped
        return [
            KernelEvents::CONTROLLER_ARGUMENTS => ['method' => 'onKernelControllerArguments', 'priority' => -10100, 'after' => ControllerAttributesListener::class],
        ];
    }

    private function mapQueryString(Request $request, ArgumentMetadata $argument, MapQueryString $attribute): ?object
    {
        $serializer = $this->getSerializer($attribute->serializer);

        // a named parameter holding a JSON document, e.g. ?filter={"page":1}
        if (null !== $attribute->key && \is_string($data = $request->query->all()[$attribute->key] ?? null)) {
            if ('' === $data && !$attribute->mapWhenEmpty) {
                return null;
            }

            try {
                return $serializer->deserialize($data, $argument->getType(), 'json', self::CONTEXT_DESERIALIZE + $attribute->serializationContext);
            } catch (NotEncodableValueException $e) {
                throw new BadRequestHttpException(\sprintf('Query parameter "%s" contains invalid "json" data.', $attribute->key), $e);
            } catch (UnexpectedPropertyException $e) {
                throw new BadRequestHttpException(\sprintf('Query parameter "%s" contains invalid "%s" property.', $attribute->key, $e->property), $e);
            }
        }

        if (!($data = $request->query->all($attribute->key)) && ($argument->isNullable() || $argument->hasDefaultValue()) && !$attribute->mapWhenEmpty) {
            return null;
        }

        return $serializer->denormalize($data, $argument->getType(), 'csv', $attribute->serializationContext + self::CONTEXT_DENORMALIZE + ['filter_bool' => true]);
    }

    private function mapRequestPayload(Request $request, ArgumentMetadata $argument, MapRequestPayload $attribute): object|array|null
    {
        $serializer = $this->getSerializer($attribute->serializer);

        if ('' === $data = $request->request->all() ?: $request->getContent()) {
            if ($attribute->mapWhenEmpty || $request->files->count()) {
                $data = [];
            } elseif ($argument->isNullable() || $argument->hasDefaultValue()) {
                return null;
            }
        }

        if (null === $format = $request->getContentTypeFormat()) {
            throw new UnsupportedMediaTypeHttpException('Unsupported format.');
        }

        if ($attribute->acceptFormat && !\in_array($format, (array) $attribute->acceptFormat, true)) {
            throw new UnsupportedMediaTypeHttpException(\sprintf('Unsupported format, expects "%s", but "%s" given.', implode('", "', (array) $attribute->acceptFormat), $format));
        }

        $suffixFormat = Request::getStructuredSuffixFormat($request->headers->get('CONTENT_TYPE'));
        if (!$serializer instanceof DecoderInterface || !$serializer->supportsDecoding($format)) {
            $format = $suffixFormat ?? $format;
        }

        if (!$attribute->acceptFormat && !\in_array($format, ['form', 'json', 'xml'], true) && !\in_array($suffixFormat, ['json', 'xml'], true)) {
            throw new UnsupportedMediaTypeHttpException(\sprintf('Unsupported format, "%s" must be explicitly listed in "acceptFormat".', $format));
        }

        $type = match (true) {
            $argument->isVariadic() => ($attribute->type ?? $argument->getType()).'[]',
            'array' === $argument->getType() && null !== $attribute->type => $attribute->type.'[]',
            default => $argument->getType(),
        };

        if (\is_array($data)) {
            $data = $this->mergeParamsAndFiles($data, self::wrapUploadedFiles($request->files->all(), $type));

            return $serializer->denormalize($data, $type, self::hasNonStringScalar($data) ? $format : 'csv', $attribute->serializationContext + self::CONTEXT_DENORMALIZE + ('form' === $format ? ['filter_bool' => true] : []));
        }

        if ('form' === $format) {
            throw new BadRequestHttpException('Request payload contains invalid "form" data.');
        }

        try {
            return $serializer->deserialize($data, $type, $format, self::CONTEXT_DESERIALIZE + $attribute->serializationContext);
        } catch (UnsupportedFormatException $e) {
            throw new UnsupportedMediaTypeHttpException(\sprintf('Unsupported format: "%s".', $format), $e);
        } catch (NotEncodableValueException $e) {
            throw new BadRequestHttpException(\sprintf('Request payload contains invalid "%s" data.', $format), $e);
        } catch (UnexpectedPropertyException $e) {
            throw new BadRequestHttpException(\sprintf('Request payload contains invalid "%s" property.', $e->property), $e);
        } catch (NotNormalizableValueException $e) {
            if (!str_ends_with($type, '[]') || !$serializer instanceof DecoderInterface || \is_array($data = $serializer->decode($data, $format, self::CONTEXT_DESERIALIZE + $attribute->serializationContext))) {
                throw $e;
            }

            throw new PartialDenormalizationException(null, [NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Data expected to be of type "array" ("%s" given).', get_debug_type($data)), $data, ['array'], null, true, 0, $e)]);
        }
    }

    private function mapUploadedFile(Request $request, ArgumentMetadata $argument, MapUploadedFile $attribute): UploadedFile|array|null
    {
        if ($files = $request->files->get($attribute->name ?? $argument->getName())) {
            $isList = \in_array($argument->getType(), ['array', 'iterable'], true);

            if (!\is_array($files)) {
                return $argument->isVariadic() || $isList ? [$files] : $files;
            }

            if (!$isList && is_a($argument->getType(), \SplFileInfo::class, true)) {
                foreach ($argument->isVariadic() ? $files : [$files] as $key => $file) {
                    if (\is_array($file)) {
                        throw new PartialDenormalizationException(null, [NotNormalizableValueException::createForUnexpectedDataType('Data expected to be of type "file" ("array" given).', $file, ['file'], $argument->getName().($argument->isVariadic() ? '['.$key.']' : ''), true)]);
                    }
                }
            }

            return $files;
        }

        if ($argument->isNullable() || $argument->hasDefaultValue()) {
            return null;
        }

        return 'array' === $argument->getType() ? [] : null;
    }

    /**
     * Wraps uploaded files so that the serializer gives them only to properties and parameters typed for files.
     *
     * A file sent for a property whose native type accepts it stays as is, so that this also works without a type extractor.
     */
    private static function wrapUploadedFiles(array $files, string $type): array
    {
        $class = class_exists($type) ? new \ReflectionClass($type) : null;

        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFile) {
                if (!\is_string($key) || !$class?->hasProperty($key) || !self::acceptsFile($class->getProperty($key)->getType(), $file)) {
                    $files[$key] = new UploadedFileReference($file);
                }
            } elseif (\is_array($file)) {
                array_walk_recursive($file, static function (&$f) {
                    if ($f instanceof UploadedFile) {
                        $f = new UploadedFileReference($f);
                    }
                });
                $files[$key] = $file;
            }
        }

        return $files;
    }

    private static function acceptsFile(?\ReflectionType $type, UploadedFile $file): bool
    {
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $t) {
            if ($t instanceof \ReflectionNamedType && is_a($t->getName(), \SplFileInfo::class, true) && $file instanceof ($t->getName())) {
                return true;
            }
        }

        return false;
    }

    private function mergeParamsAndFiles(array $params, array $files): array
    {
        $isFilesList = array_is_list($files);

        foreach ($params as $key => $value) {
            if (\is_array($value) && \is_array($files[$key] ?? null)) {
                $params[$key] = $this->mergeParamsAndFiles($value, $files[$key]);
                unset($files[$key]);
            }
        }

        if (!$isFilesList) {
            return array_replace($params, $files);
        }

        foreach ($files as $value) {
            $params[] = $value;
        }

        return $params;
    }

    private function resolveValidationGroups(Expression|string|GroupSequence|\Closure|array|null $validationGroups, ControllerArgumentsEvent $event): string|GroupSequence|array|null
    {
        if ($validationGroups instanceof Expression || $validationGroups instanceof \Closure) {
            $validationGroups = $event->evaluate($validationGroups, $this->expressionLanguage);
        }

        if (null === $validationGroups || \is_string($validationGroups) || $validationGroups instanceof GroupSequence) {
            return $validationGroups;
        }

        if (!\is_array($validationGroups)) {
            throw new \LogicException('The validation groups expression or closure must return a string, an array of strings, or a GroupSequence.');
        }

        foreach ($validationGroups as $group) {
            if ($group instanceof Expression) {
                throw new \LogicException('Nested expressions in validation groups are not supported. Use a single Expression or a list of strings (or a GroupSequence) instead.');
            }

            if ($group instanceof \Closure) {
                throw new \LogicException('Nested closures in validation groups are not supported. Use a single Closure or a list of strings (or a GroupSequence) instead.');
            }

            if ($group instanceof GroupSequence) {
                throw new \LogicException('GroupSequence cannot be used inside an array of validation groups. Pass the GroupSequence as the top-level validationGroups value instead.');
            }

            if (!\is_string($group)) {
                throw new \LogicException('Validation groups must be strings.');
            }
        }

        return $validationGroups;
    }

    private static function hasNonStringScalar(array $data): bool
    {
        $stack = [$data];

        while ($stack) {
            foreach (array_pop($stack) as $v) {
                if (\is_array($v)) {
                    $stack[] = $v;
                } elseif (!\is_string($v) && \is_scalar($v)) {
                    // uploaded files are merged into the payload of a "form" request, as objects or as null when the
                    // file input is left empty; they are not scalars and must not make the payload look like a typed one
                    return true;
                }
            }
        }

        return false;
    }

    private function getSerializer(?string $name): SerializerInterface&DenormalizerInterface
    {
        if (null === $name) {
            return $this->serializer;
        }

        if (!$this->serializers?->has($name)) {
            $availableSerializers = $this->serializers instanceof ServiceProviderInterface ? array_keys($this->serializers->getProvidedServices()) : [];

            throw new \InvalidArgumentException(\sprintf('Serializer "%s" does not exist. Did you forget to configure it?%s', $name, $availableSerializers ? \sprintf(' Available serializers: "%s".', implode('", "', $availableSerializers)) : ''));
        }

        $serializer = $this->serializers->get($name);

        if (!$serializer instanceof SerializerInterface || !$serializer instanceof DenormalizerInterface) {
            throw new \LogicException(\sprintf('Serializer "%s" must implement both "%s" and "%s", "%s" given.', $name, SerializerInterface::class, DenormalizerInterface::class, get_debug_type($serializer)));
        }

        return $serializer;
    }
}
