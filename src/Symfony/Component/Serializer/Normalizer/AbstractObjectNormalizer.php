<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Normalizer;

use Doctrine\Persistence\Proxy as DoctrineProxy;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\PropertyInfo\Type;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\UnsupportedException;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\AttributeMetadataInterface;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;

/**
 * Base class for a normalizer dealing with objects.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
abstract class AbstractObjectNormalizer extends AbstractNormalizer
{
    /**
     * Set to true to respect the max depth metadata on fields.
     */
    public const ENABLE_MAX_DEPTH = 'enable_max_depth';

    /**
     * How to track the current depth in the context.
     */
    public const DEPTH_KEY_PATTERN = 'depth_%s::%s';

    /**
     * While denormalizing, we can verify that types match.
     *
     * You can disable this by setting this flag to true.
     */
    public const DISABLE_TYPE_ENFORCEMENT = 'disable_type_enforcement';

    /**
     * Flag to control whether fields with the value `null` should be output
     * when normalizing or omitted.
     */
    public const SKIP_NULL_VALUES = 'skip_null_values';

    /**
     * Flag to control whether uninitialized PHP>=7.4 typed class properties
     * should be excluded when normalizing.
     */
    public const SKIP_UNINITIALIZED_VALUES = 'skip_uninitialized_values';

    /**
     * Callback to allow to set a value for an attribute when the max depth has
     * been reached.
     *
     * If no callback is given, the attribute is skipped. If a callable is
     * given, its return value is used (even if null).
     *
     * The arguments are:
     *
     * - mixed  $attributeValue value of this field
     * - object $object         the whole object being normalized
     * - string $attributeName  name of the attribute being normalized
     * - string $format         the requested format
     * - array  $context        the serialization context
     */
    public const MAX_DEPTH_HANDLER = 'max_depth_handler';

    /**
     * Specify which context key are not relevant to determine which attributes
     * of an object to (de)normalize.
     */
    public const EXCLUDE_FROM_CACHE_KEY = 'exclude_from_cache_key';

    /**
     * Flag to tell the denormalizer to also populate existing objects on
     * attributes of the main object.
     *
     * Setting this to true is only useful if you also specify the root object
     * in OBJECT_TO_POPULATE.
     */
    public const DEEP_OBJECT_TO_POPULATE = 'deep_object_to_populate';

    /**
     * Flag to control whether an empty object should be kept as an object (in
     * JSON: {}) or converted to a list (in JSON: []).
     */
    public const PRESERVE_EMPTY_OBJECTS = 'preserve_empty_objects';

    /**
     * The next types of a union are skipped once the nested values that were denormalized again exceed this many times the size of the value.
     */
    private const MAX_UNION_REDO_RATIO = 16;

    private array $typesCache = [];
    private array $attributesCache = [];
    private array $typePropertiesCache = [];
    private readonly \Closure $objectClassResolver;

    /**
     * @var ClassDiscriminatorResolverInterface|null
     */
    protected $classDiscriminatorResolver;

    public function __construct(
        ?ClassMetadataFactoryInterface $classMetadataFactory = null,
        ?NameConverterInterface $nameConverter = null,
        private ?PropertyTypeExtractorInterface $propertyTypeExtractor = null,
        ?ClassDiscriminatorResolverInterface $classDiscriminatorResolver = null,
        ?callable $objectClassResolver = null,
        array $defaultContext = [],
    ) {
        parent::__construct($classMetadataFactory, $nameConverter, $defaultContext);

        if (isset($this->defaultContext[self::MAX_DEPTH_HANDLER]) && !\is_callable($this->defaultContext[self::MAX_DEPTH_HANDLER])) {
            throw new InvalidArgumentException(\sprintf('The "%s" given in the default context is not callable.', self::MAX_DEPTH_HANDLER));
        }

        $this->defaultContext[self::EXCLUDE_FROM_CACHE_KEY] = array_merge($this->defaultContext[self::EXCLUDE_FROM_CACHE_KEY] ?? [], [self::CIRCULAR_REFERENCE_LIMIT_COUNTERS]);

        if ($classMetadataFactory) {
            $classDiscriminatorResolver ??= new ClassDiscriminatorFromClassMetadata($classMetadataFactory);
        }
        $this->classDiscriminatorResolver = $classDiscriminatorResolver;
        $this->objectClassResolver = ($objectClassResolver ?? 'get_class')(...);
    }

    /**
     * @param array $context
     *
     * @return bool
     */
    public function supportsNormalization(mixed $data, ?string $format = null /* , array $context = [] */)
    {
        return \is_object($data) && !$data instanceof \Traversable;
    }

    /**
     * @return array|string|int|float|bool|\ArrayObject|null
     */
    public function normalize(mixed $object, ?string $format = null, array $context = [])
    {
        $context['_read_attributes'] = true;

        if (!isset($context['cache_key'])) {
            $context['cache_key'] = $this->getCacheKey($format, $context);
        }

        $this->validateCallbackContext($context);

        if ($this->isCircularReference($object, $context)) {
            return $this->handleCircularReference($object, $format, $context);
        }

        $data = [];
        $stack = [];
        $attributes = $this->getAttributes($object, $format, $context);
        $class = ($this->objectClassResolver)($object);
        $classMetadata = $this->classMetadataFactory?->getMetadataFor($class);
        $attributesMetadata = $this->classMetadataFactory?->getMetadataFor($class)->getAttributesMetadata();
        if (isset($context[self::MAX_DEPTH_HANDLER])) {
            $maxDepthHandler = $context[self::MAX_DEPTH_HANDLER];
            if (!\is_callable($maxDepthHandler)) {
                throw new InvalidArgumentException(\sprintf('The "%s" given in the context is not callable.', self::MAX_DEPTH_HANDLER));
            }
        } else {
            $maxDepthHandler = null;
        }

        foreach ($attributes as $attribute) {
            $maxDepthReached = false;
            if (null !== $attributesMetadata && ($maxDepthReached = $this->isMaxDepthReached($attributesMetadata, $class, $attribute, $context)) && !$maxDepthHandler) {
                continue;
            }

            $attributeContext = $this->getAttributeNormalizationContext($object, $attribute, $context);

            try {
                $attributeValue = $attribute === $this->classDiscriminatorResolver?->getMappingForMappedObject($object)?->getTypeProperty()
                    ? $this->classDiscriminatorResolver?->getTypeForMappedObject($object)
                    : $this->getAttributeValue($object, $attribute, $format, $attributeContext);
            } catch (UninitializedPropertyException $e) {
                if ($context[self::SKIP_UNINITIALIZED_VALUES] ?? $this->defaultContext[self::SKIP_UNINITIALIZED_VALUES] ?? true) {
                    continue;
                }
                throw $e;
            }

            if ($maxDepthReached) {
                $attributeValue = $maxDepthHandler($attributeValue, $object, $attribute, $format, $attributeContext);
            }

            $stack[$attribute] = $this->applyCallbacks($attributeValue, $object, $attribute, $format, $attributeContext);
        }

        foreach ($stack as $attribute => $attributeValue) {
            $attributeContext = $this->getAttributeNormalizationContext($object, $attribute, $context);

            if (!$this->serializer instanceof NormalizerInterface) {
                if (null === $attributeValue || \is_scalar($attributeValue)) {
                    $data = $this->updateData($data, $attribute, $attributeValue, $class, $format, $attributeContext, $attributesMetadata, $classMetadata);
                    continue;
                }
                throw new LogicException(\sprintf('Cannot normalize attribute "%s" because the injected serializer is not a normalizer.', $attribute));
            }

            $childContext = $this->createChildContext($attributeContext, $attribute, $format);

            $data = $this->updateData($data, $attribute, $this->serializer->normalize($attributeValue, $format, $childContext), $class, $format, $attributeContext, $attributesMetadata, $classMetadata);
        }

        $preserveEmptyObjects = $context[self::PRESERVE_EMPTY_OBJECTS] ?? $this->defaultContext[self::PRESERVE_EMPTY_OBJECTS] ?? false;
        if ($preserveEmptyObjects && !$data) {
            return new \ArrayObject();
        }

        return $data;
    }

    /**
     * Computes the normalization context merged with current one. Metadata always wins over global context, as more specific.
     *
     * @internal
     */
    protected function getAttributeNormalizationContext(object $object, string $attribute, array $context): array
    {
        if (null === $metadata = $this->getAttributeMetadata($object, $attribute)) {
            return $context;
        }

        if (!$metadataContext = $metadata->getNormalizationContextForGroups($this->getGroups($context))) {
            return $context;
        }

        // the attributes cached for the children depend on the options that the metadata changes
        if ($context['cache_key'] ?? false) {
            $context['cache_key'] = false === ($metadataKey = $this->getCacheKey(null, $metadataContext)) ? false : $context['cache_key'].'-'.$metadataKey;
        }

        return array_merge($context, $metadataContext);
    }

    /**
     * Returns the attribute that the metadata or the callbacks declare for the key.
     *
     * Setters and adders are also reached through other spellings of their attribute, like a different case.
     */
    private function getAttributeForMetadata(string $class, string $attribute, array $context): string
    {
        $declaredAttributes = array_merge(
            $this->classMetadataFactory ? array_keys($this->classMetadataFactory->getMetadataFor($class)->getAttributesMetadata()) : [],
            array_keys($context[self::CALLBACKS] ?? []),
            array_keys($this->defaultContext[self::CALLBACKS] ?? [])
        );

        if (\in_array($attribute, $declaredAttributes, true)) {
            return $attribute;
        }

        $foldedAttribute = strtolower(str_replace(['_', ' '], '', $attribute));
        foreach ($declaredAttributes as $declaredAttribute) {
            if ($foldedAttribute === strtolower(str_replace(['_', ' '], '', $declaredAttribute))) {
                return (string) $declaredAttribute;
            }
        }

        return $attribute;
    }

    /**
     * @return object
     */
    protected function instantiateObject(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, array|bool $allowedAttributes, ?string $format = null)
    {
        if ($class !== $mappedClass = $this->getMappedClass($data, $class, $format, $context)) {
            return $this->instantiateObject($data, $mappedClass, $context, new \ReflectionClass($mappedClass), $allowedAttributes, $format);
        }

        return parent::instantiateObject($data, $class, $context, $reflectionClass, $allowedAttributes, $format);
    }

    /**
     * Gets and caches attributes for the given object, format and context.
     *
     * @return string[]
     */
    protected function getAttributes(object $object, ?string $format, array $context): array
    {
        $class = ($this->objectClassResolver)($object);
        $key = $class.'-'.$context['cache_key'];

        if (isset($this->attributesCache[$key])) {
            return $this->attributesCache[$key];
        }

        if (1000 < \count($this->attributesCache)) {
            // stop memory leak if there are many keys
            $this->attributesCache = \array_slice($this->attributesCache, 500, null, true);
        }

        $allowedAttributes = $this->getAllowedAttributes($object, $context, true);

        if (false !== $allowedAttributes) {
            if ($context['cache_key']) {
                $this->attributesCache[$key] = $allowedAttributes;
            }

            return $allowedAttributes;
        }

        $attributes = $this->extractAttributes($object, $format, $context);

        if ($mapping = $this->classDiscriminatorResolver?->getMappingForMappedObject($object)) {
            array_unshift($attributes, $mapping->getTypeProperty());
        }

        if ($context['cache_key'] && \stdClass::class !== $class) {
            $this->attributesCache[$key] = $attributes;
        }

        return $attributes;
    }

    /**
     * Extracts attributes to normalize from the class of the given object, format and context.
     *
     * @return string[]
     */
    abstract protected function extractAttributes(object $object, ?string $format = null, array $context = []);

    /**
     * Gets the attribute value.
     *
     * @return mixed
     *
     * @throws UninitializedPropertyException When the attribute exists but is not initialized on the object
     */
    abstract protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []);

    /**
     * @param array $context
     *
     * @return bool
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null /* , array $context = [] */)
    {
        return class_exists($type) || (interface_exists($type, false) && null !== $this->classDiscriminatorResolver?->getMappingForClass($type));
    }

    /**
     * @return mixed
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = [])
    {
        if ($data instanceof $type) {
            return $data;
        }

        $context['_read_attributes'] = false;

        if (!isset($context['cache_key'])) {
            $context['cache_key'] = $this->getCacheKey($format, $context);
        }

        $this->validateCallbackContext($context);

        if (null === $data && isset($context['value_type']) && $context['value_type'] instanceof Type && $context['value_type']->isNullable()) {
            return null;
        }

        if (XmlEncoder::FORMAT === $format && !\is_array($data)) {
            $data = ['#' => $data];
        } elseif (isset($context['_union_member']) && !\is_array($data) && !\is_object($data)) {
            throw new UnsupportedException(\sprintf('Data expected to be an array or an object to denormalize "%s" as a member of a union type, "%s" given.', $type, get_debug_type($data)));
        }

        unset($context['_union_member']);

        $normalizedData = $this->prepareForDenormalization($data);
        $extraAttributes = [];

        if (isset($context['_union_work'])) {
            ++$context['_union_work'][0];
            $context['_union_work'][1] += 1 + \count($normalizedData);
        }

        $mappedClass = $this->getMappedClass($normalizedData, $type, $format, $context);

        $nestedAttributes = $this->getNestedAttributes($mappedClass);
        $nestedData = $originalNestedData = [];
        $propertyAccessor = PropertyAccess::createPropertyAccessorBuilder()->enableExceptionOnInvalidIndex()->getPropertyAccessor();
        foreach ($nestedAttributes as $property => $serializedPath) {
            try {
                $value = $propertyAccessor->getValue($normalizedData, $serializedPath);
                $convertedProperty = $this->nameConverter ? $this->nameConverter->normalize($property, $mappedClass, $format, $context) : $property;
                $nestedData[$convertedProperty] = $value;
                $originalNestedData[$property] = $value;
                $normalizedData = $this->removeNestedValue($serializedPath->getElements(), $normalizedData);
            } catch (NoSuchIndexException) {
            }
        }

        $normalizedData = $nestedData + $normalizedData;

        // Nested discriminator maps pick the class one level at a time
        $visitedClasses = [$mappedClass => true];
        while (!isset($visitedClasses[$nextClass = $this->getMappedClass($normalizedData, $mappedClass, $format, $context)])) {
            $visitedClasses[$nextClass] = true;
            $mappedClass = $nextClass;
        }

        $allowedAttributes = $this->getAllowedAttributes($mappedClass, $context, true);
        $excludedTypeProperties = [];

        if (false !== $allowedAttributes && null !== $this->classDiscriminatorResolver) {
            $typeProperties = [];

            if (null !== $mapping = $this->classDiscriminatorResolver->getMappingForMappedObject($mappedClass)) {
                $typeProperties[] = $mapping->getTypeProperty();
            }

            foreach ([$mappedClass => $mappedClass] + class_parents($mappedClass) + class_implements($mappedClass) as $declaringClass) {
                if (is_a($declaringClass, $type, true) && null !== $mapping = $this->classDiscriminatorResolver->getMappingForClass($declaringClass)) {
                    $allowedAttributes[] = $typeProperties[] = $mapping->getTypeProperty();
                }
            }

            // A type property is read to pick the class, but it's written only when the metadata of the class allows it
            $groups = $this->getGroups($context);
            // The type property doesn't pick the class of an existing object, so it needs a group like the other attributes
            $isGroupRequired = null !== $this->extractObjectToPopulate($type, $context, self::OBJECT_TO_POPULATE);

            foreach ($typeProperties as $typeProperty) {
                $attributeMetadata = $this->getAttributeMetadata($mappedClass, $typeProperty);
                $attributeGroups = $attributeMetadata?->getGroups() ?? [];

                if ($attributeMetadata?->isIgnored() || ($groups && ($attributeGroups || $isGroupRequired) && !array_intersect(array_merge($attributeGroups, ['*']), $groups))) {
                    $excludedTypeProperties[$typeProperty] = true;
                }
            }

            $allowedAttributes = array_diff($allowedAttributes, array_keys($excludedTypeProperties));
        }

        $originalNormalizedData = $normalizedData;
        unset($context['_denormalized_constructor_arguments']);
        $object = $this->instantiateObject($normalizedData, $mappedClass, $context, new \ReflectionClass($mappedClass), $allowedAttributes, $format);
        $resolvedClass = ($this->objectClassResolver)($object);

        // the arguments of a constructor that failed are denormalized already
        $denormalizedArguments = $context['_denormalized_constructor_arguments'] ?? [];
        unset($context['_denormalized_constructor_arguments']);

        foreach ($normalizedData as $attribute => $value) {
            if (isset($context['_max_collected_denormalization_errors']) && \count($context['not_normalizable_value_exceptions'] ?? []) >= $context['_max_collected_denormalization_errors']) {
                break;
            }

            $isDenormalized = \array_key_exists($attribute, $denormalizedArguments);
            if ($isDenormalized) {
                $value = $denormalizedArguments[$attribute];
            }

            if ($this->nameConverter) {
                $notConverted = $attribute;
                $attribute = $this->nameConverter->denormalize($attribute, $resolvedClass, $format, $context);
                if (isset($nestedData[$notConverted]) && !isset($originalNestedData[$attribute])) {
                    throw new LogicException(\sprintf('Duplicate values for key "%s" found. One value is set via the SerializedPath attribute: "%s", the other one is set via the SerializedName attribute: "%s".', $notConverted, implode('->', $nestedAttributes[$notConverted]->getElements()), $attribute));
                }

                if ($attribute === $notConverted
                    && ($normalizedAttribute = $this->nameConverter->normalize($attribute, $resolvedClass, $format, $context)) !== $attribute
                ) {
                    if (!($context[self::ALLOW_EXTRA_ATTRIBUTES] ?? $this->defaultContext[self::ALLOW_EXTRA_ATTRIBUTES])
                        && (false === $allowedAttributes || \in_array($attribute, $allowedAttributes, true))
                    ) {
                        // Input was in wrong format (e.g., camelCase when snake_case expected)
                        $extraAttributes[] = $notConverted;

                        continue;
                    }

                    if (\array_key_exists($normalizedAttribute, $originalNormalizedData)) {
                        // The key matching the serialized name is more specific, it wins over the one matching the property name
                        continue;
                    }
                }
            }

            if ((false !== $allowedAttributes && !\in_array($attribute, $allowedAttributes)) || !$this->isAllowedAttribute($resolvedClass, $attribute, $format, $context)) {
                if (!($context[self::ALLOW_EXTRA_ATTRIBUTES] ?? $this->defaultContext[self::ALLOW_EXTRA_ATTRIBUTES]) && !isset($excludedTypeProperties[$attribute])) {
                    $extraAttributes[] = $attribute;
                }

                continue;
            }

            $declaredAttribute = $this->getAttributeForMetadata($resolvedClass, $attribute, $context);
            $attributeContext = $this->getAttributeDenormalizationContext($resolvedClass, $declaredAttribute, $context);
            // errors report the key as it was sent
            $attributeContext['deserialization_path'] = ($context['deserialization_path'] ?? false) ? $context['deserialization_path'].'.'.$attribute : $attribute;

            $types = $this->getTypes($resolvedClass, $attribute);

            // normalizers without a type extractor may resolve types themselves and use the current value;
            // ObjectNormalizer doesn't use it untyped, and reading it could call any method named after the attribute
            if ((null !== $types || (null === $this->propertyTypeExtractor && !$this instanceof ObjectNormalizer)) && ($attributeContext[self::DEEP_OBJECT_TO_POPULATE] ?? $this->defaultContext[self::DEEP_OBJECT_TO_POPULATE] ?? false)) {
                $discriminatorMapping = $this->classDiscriminatorResolver?->getMappingForMappedObject($object);

                try {
                    $attributeContext[self::OBJECT_TO_POPULATE] = $attribute === $discriminatorMapping?->getTypeProperty()
                        ? $discriminatorMapping
                        : $this->getAttributeValue($object, $attribute, $format, $attributeContext);
                } catch (NoSuchPropertyException) {
                } catch (UninitializedPropertyException $e) {
                    if (!($context[self::SKIP_UNINITIALIZED_VALUES] ?? $this->defaultContext[self::SKIP_UNINITIALIZED_VALUES] ?? true)) {
                        throw $e;
                    }
                }
            }

            if (!$isDenormalized) {
                if (null !== $types) {
                    try {
                        $value = $this->validateAndDenormalize($types, $resolvedClass, $attribute, $value, $format, $attributeContext);
                    } catch (NotNormalizableValueException $exception) {
                        if (isset($context['not_normalizable_value_exceptions'])) {
                            $context['not_normalizable_value_exceptions'][] = $exception;
                            continue;
                        }
                        throw $exception;
                    }
                }

                $value = $this->applyCallbacks($value, $resolvedClass, $declaredAttribute, $format, $attributeContext);
            }

            try {
                $this->setAttributeValue($object, $attribute, $value, $format, $attributeContext);
            } catch (NotNormalizableValueException $exception) {
                if (isset($context['not_normalizable_value_exceptions'])) {
                    $context['not_normalizable_value_exceptions'][] = $exception;
                    continue;
                }
                throw $exception;
            }
        }

        if ($extraAttributes) {
            throw new ExtraAttributesException($extraAttributes);
        }

        return $object;
    }

    /**
     * @return void
     *
     * @throws NotNormalizableValueException When the value cannot be assigned to the attribute (e.g. type mismatch)
     */
    abstract protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []);

    /**
     * Validates the submitted data and denormalizes it.
     *
     * @param Type[] $types
     *
     * @throws NotNormalizableValueException
     * @throws ExtraAttributesException
     * @throws MissingConstructorArgumentsException
     * @throws LogicException
     */
    private function validateAndDenormalize(array $types, string $currentClass, string $attribute, mixed $data, ?string $format, array $context): mixed
    {
        $expectedTypes = [];
        $isUnionType = \count($types) > 1;
        $e = null;
        $extraAttributesException = null;
        $missingConstructorArgumentsException = null;
        $isNullable = false;
        $originalData = $data;
        $work = $start = null;
        $redo = 0;
        if ($isUnionType) {
            // These counters are shared with the nested values. They count the denormalized objects, their size,
            // the size that other types of a union denormalized again, and the types that were skipped.
            $work = &$context['_union_work'];
            $start = $work = $work ?? [0, 0, 0, 0];
        }
        foreach ($types as $type) {
            // each type of a union gets the data as given, not as changed for the previous type
            $data = $originalData;

            if (null === $data && $type->isNullable()) {
                return null;
            }

            $attempt = $work;
            // A type is skipped when a nested union skipped one, or when too many nested values were denormalized again
            $skip = $redo && ($work[3] > $start[3] || $work[2] - $start[2] > max(self::MAX_UNION_REDO_RATIO, \count($types)) * ($work[1] - $start[1] - $work[2] + $start[2]));

            $collectionValueType = $type->isCollection() ? $type->getCollectionValueTypes()[0] ?? null : null;
            $collectionKeyTypes = array_map(static fn (Type $t) => $t->getBuiltinType(), $type->getCollectionKeyTypes());

            // Fix a collection that contains the only one element
            // This is special to xml format only
            // When the keys cannot be int, an array with other keys is the collection itself, not its only element
            if ('xml' === $format && null !== $collectionValueType && (!\is_array($data) || (!\is_int(key($data)) && (!$collectionKeyTypes || \in_array(Type::BUILTIN_TYPE_INT, $collectionKeyTypes, true))))) {
                $data = [$data];
            }

            // This try-catch should cover all NotNormalizableValueException (and all return branches after the first
            // exception) so we could try denormalizing all types of an union type. If the target type is not an union
            // type, we will just re-throw the caught exception.
            // In the case of no denormalization succeeds with an union type, it will fall back to the default exception
            // with the acceptable types list.
            try {
                // In XML and CSV all basic datatypes are represented as strings, it is e.g. not possible to determine,
                // if a value is meant to be a string, float, int or a boolean value from the serialized representation.
                // That's why we have to transform the values, if one of these non-string basic datatypes is expected.
                $builtinType = $type->getBuiltinType();
                if (\is_string($data) && (XmlEncoder::FORMAT === $format || CsvEncoder::FORMAT === $format)) {
                    if ('' === $data) {
                        if (Type::BUILTIN_TYPE_ARRAY === $builtinType) {
                            return [];
                        }

                        if (Type::BUILTIN_TYPE_STRING === $builtinType) {
                            return '';
                        }

                        // Don't return null yet because Object-types that come first may accept empty-string too
                        $isNullable = $isNullable ?: $type->isNullable();
                    }

                    switch ($builtinType) {
                        case Type::BUILTIN_TYPE_BOOL:
                            // according to https://www.w3.org/TR/xmlschema-2/#boolean, valid representations are "false", "true", "0" and "1"
                            if ('false' === $data || '0' === $data) {
                                $data = false;
                            } elseif ('true' === $data || '1' === $data) {
                                $data = true;
                            } else {
                                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be bool ("%s" given).', $attribute, $currentClass, $data), $data, [Type::BUILTIN_TYPE_BOOL], $context['deserialization_path'] ?? null);
                            }
                            break;
                        case Type::BUILTIN_TYPE_INT:
                            if (ctype_digit(isset($data[0]) && '-' === $data[0] ? substr($data, 1) : $data)) {
                                $data = (int) $data;
                            } else {
                                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be int ("%s" given).', $attribute, $currentClass, $data), $data, [Type::BUILTIN_TYPE_INT], $context['deserialization_path'] ?? null);
                            }
                            break;
                        case Type::BUILTIN_TYPE_FLOAT:
                            if (is_numeric($data)) {
                                return (float) $data;
                            }

                            return match ($data) {
                                'NaN' => \NAN,
                                'INF' => \INF,
                                '-INF' => -\INF,
                                default => throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be float ("%s" given).', $attribute, $currentClass, $data), $data, [Type::BUILTIN_TYPE_FLOAT], $context['deserialization_path'] ?? null),
                            };
                    }
                }

                if (null !== $collectionValueType && Type::BUILTIN_TYPE_OBJECT === $collectionValueType->getBuiltinType()) {
                    $builtinType = Type::BUILTIN_TYPE_OBJECT;
                    $class = $collectionValueType->getClassName().'[]';

                    if ($collectionKeyType = $type->getCollectionKeyTypes()) {
                        $context['key_type'] = \count($collectionKeyType) > 1 ? $collectionKeyType : $collectionKeyType[0];
                    }

                    $context['value_type'] = $collectionValueType;
                } elseif ($type->isCollection() && ($collectionValueType = $type->getCollectionValueTypes()) && Type::BUILTIN_TYPE_ARRAY === $collectionValueType[0]->getBuiltinType()) {
                    // get inner type for any nested array
                    [$innerType] = $collectionValueType;

                    // note that it will break for any other builtinType
                    $dimensions = '[]';
                    while ($innerType->getCollectionValueTypes() && Type::BUILTIN_TYPE_ARRAY === $innerType->getBuiltinType()) {
                        $dimensions .= '[]';
                        [$innerType] = $innerType->getCollectionValueTypes();
                    }

                    if (null !== $innerType->getClassName()) {
                        // the builtinType is the inner one and the class is the class followed by []...[]
                        $builtinType = $innerType->getBuiltinType();
                        $class = $innerType->getClassName().$dimensions;

                        if ($collectionKeyType = $type->getCollectionKeyTypes()) {
                            $context['key_type'] = \count($collectionKeyType) > 1 ? $collectionKeyType : $collectionKeyType[0];
                        }

                        $context['value_type'] = $collectionValueType[0];
                    } else {
                        // default fallback (keep it as array)
                        $builtinType = $type->getBuiltinType();
                        $class = $type->getClassName();
                    }
                } else {
                    $builtinType = $type->getBuiltinType();
                    $class = $type->getClassName();
                }

                $expectedTypes[Type::BUILTIN_TYPE_OBJECT === $builtinType && $class ? $class : $builtinType] = true;

                if (Type::BUILTIN_TYPE_OBJECT === $builtinType && null !== $class) {
                    if ($data instanceof $class) {
                        return $data;
                    }

                    if (!$this->serializer instanceof DenormalizerInterface) {
                        throw new LogicException(\sprintf('Cannot denormalize attribute "%s" for class "%s" because injected serializer is not a denormalizer.', $attribute, $class));
                    }

                    $childContext = $this->createChildContext($context, $attribute, $format);
                    if (($isUnionType || $type->isNullable()) && !\is_array($data) && !\is_object($data)) {
                        // object normalizers leave a scalar to the other types of the union instead of building an empty object from it
                        $childContext['_union_member'] = true;
                    }
                    if ($skip) {
                        ++$work[3];
                    } elseif ($this->serializer->supportsDenormalization($data, $class, $format, $childContext)) {
                        $value = $this->serializer->denormalize($data, $class, $format, $childContext);

                        if ($redo) {
                            $work[2] += min($redo, $work[1] - $attempt[1] - $work[2] + $attempt[2]);
                        }

                        return $value;
                    }
                }

                // JSON only has a Number type corresponding to both int and float PHP types.
                // PHP's json_encode, JavaScript's JSON.stringify, Go's json.Marshal as well as most other JSON encoders convert
                // floating-point numbers like 12.0 to 12 (the decimal part is dropped when possible).
                // PHP's json_decode automatically converts Numbers without a decimal part to integers.
                // To circumvent this behavior, integers are converted to floats when denormalizing JSON based formats and when
                // a float is expected.
                if (Type::BUILTIN_TYPE_FLOAT === $builtinType && \is_int($data) && null !== $format && str_contains($format, JsonEncoder::FORMAT)) {
                    return (float) $data;
                }

                if ((Type::BUILTIN_TYPE_FALSE === $builtinType && false === $data) || (Type::BUILTIN_TYPE_TRUE === $builtinType && true === $data)) {
                    return $data;
                }

                switch ($builtinType) {
                    case Type::BUILTIN_TYPE_ARRAY:
                    case Type::BUILTIN_TYPE_BOOL:
                    case Type::BUILTIN_TYPE_CALLABLE:
                    case Type::BUILTIN_TYPE_FLOAT:
                    case Type::BUILTIN_TYPE_INT:
                    case Type::BUILTIN_TYPE_ITERABLE:
                    case Type::BUILTIN_TYPE_NULL:
                    case Type::BUILTIN_TYPE_OBJECT:
                    case Type::BUILTIN_TYPE_RESOURCE:
                    case Type::BUILTIN_TYPE_STRING:
                        // an object can be a collection of objects, but not one declared as an array
                        if (('is_'.$builtinType)($data) && (Type::BUILTIN_TYPE_OBJECT !== $builtinType || Type::BUILTIN_TYPE_ARRAY !== $type->getBuiltinType())) {
                            return $data;
                        }

                        break;
                }
            } catch (UnsupportedException $unsupported) {
                // a type that does not accept the data has no error of its own to report
                if (!$isUnionType && !$type->isNullable()) {
                    throw $unsupported;
                }
            } catch (NotNormalizableValueException|InvalidArgumentException $e) {
                if (!$isUnionType && !$isNullable) {
                    throw $e;
                }

                $expectedTypes[Type::BUILTIN_TYPE_OBJECT === $builtinType && $class ? $class : $builtinType] = true;
            } catch (ExtraAttributesException $e) {
                if (!$isUnionType && !$isNullable) {
                    throw $e;
                }

                $extraAttributesException ??= $e;
            } catch (MissingConstructorArgumentsException $e) {
                if (!$isUnionType && !$isNullable) {
                    throw $e;
                }

                $missingConstructorArgumentsException ??= $e;
            }

            if ($isUnionType && $attempt !== $work) {
                $size = $work[1] - $attempt[1] - $work[2] + $attempt[2];
                $work[2] += min($redo, $size);

                if (1 < $work[0] - $attempt[0]) {
                    // This type failed after it denormalized nested objects, so the next types denormalize these objects again
                    $redo = max($redo, $size);
                }
            }
        }

        if ($isNullable) {
            return null;
        }

        if ($extraAttributesException) {
            throw $extraAttributesException;
        }

        if ($missingConstructorArgumentsException) {
            throw $missingConstructorArgumentsException;
        }

        if (!$isUnionType && $e) {
            throw $e;
        }

        if ($context[self::DISABLE_TYPE_ENFORCEMENT] ?? $this->defaultContext[self::DISABLE_TYPE_ENFORCEMENT] ?? false) {
            return $data;
        }

        throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be one of "%s" ("%s" given).', $attribute, $currentClass, implode('", "', array_keys($expectedTypes)), get_debug_type($data)), $data, array_keys($expectedTypes), $context['deserialization_path'] ?? $attribute);
    }

    /**
     * @internal
     */
    protected function denormalizeParameter(\ReflectionClass $class, \ReflectionParameter $parameter, string $parameterName, mixed $parameterData, array $context, ?string $format = null): mixed
    {
        if ($parameter->isVariadic() || null === $this->propertyTypeExtractor || null === $types = $this->getTypes($class->getName(), $parameterName)) {
            return parent::denormalizeParameter($class, $parameter, $parameterName, $parameterData, $context, $format);
        }

        $parameterData = $this->validateAndDenormalize($types, $class->getName(), $parameterName, $parameterData, $format, $context);

        return $this->applyCallbacks($parameterData, $class->getName(), $parameterName, $format, $context);
    }

    /**
     * @return Type[]|null
     */
    private function getTypes(string $currentClass, string $attribute): ?array
    {
        if (null === $this->propertyTypeExtractor) {
            return null;
        }

        $key = $currentClass.'::'.$attribute;
        if (isset($this->typesCache[$key])) {
            return false === $this->typesCache[$key] ? null : $this->typesCache[$key];
        }

        if (1000 < \count($this->typesCache)) {
            // stop memory leak if there are many keys
            $this->typesCache = \array_slice($this->typesCache, 500, null, true);
        }

        // asking PropertyInfo about attributes that the class doesn't have would fill its cache with each unknown key
        if (null !== ($name = $this->getDeclaredAttributeName($currentClass, $attribute)) && null !== $types = $this->propertyTypeExtractor->getTypes($currentClass, $name)) {
            return $this->typesCache[$key] = $types;
        }

        if ($discriminatorMapping = $this->classDiscriminatorResolver?->getMappingForClass($currentClass)) {
            if ($discriminatorMapping->getTypeProperty() === $attribute) {
                return $this->typesCache[$key] = [
                    new Type(Type::BUILTIN_TYPE_STRING),
                ];
            }

            foreach ($discriminatorMapping->getTypesMapping() as $mappedClass) {
                if (null !== ($name = $this->getDeclaredAttributeName($mappedClass, $attribute)) && null !== $types = $this->propertyTypeExtractor->getTypes($mappedClass, $name)) {
                    return $this->typesCache[$key] = $types;
                }
            }
        }

        $this->typesCache[$key] = false;

        return null;
    }

    /**
     * Returns the name of the property, getter, setter or constructor argument that the attribute refers to, as PropertyInfo lists it.
     */
    private function getDeclaredAttributeName(string $class, string $attribute): ?string
    {
        if (property_exists($class, $attribute)) {
            return $attribute;
        }

        if (method_exists($class, '__construct')) {
            foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
                if ($attribute === $parameter->name) {
                    return $attribute;
                }
            }
        }

        foreach (['get', 'set'] as $prefix) {
            if (method_exists($class, $prefix.$attribute)) {
                // method names are case-insensitive, so the name is read from the method, the way ReflectionExtractor::getProperties() does
                $name = substr((new \ReflectionMethod($class, $prefix.$attribute))->name, 3);

                return property_exists($class, lcfirst($name)) || (!property_exists($class, $name) && !preg_match('/^[A-Z]{2,}/', $name)) ? lcfirst($name) : $name;
            }
        }

        return null;
    }

    /**
     * Sets an attribute and apply the name converter if necessary.
     */
    private function updateData(array $data, string $attribute, mixed $attributeValue, string $class, ?string $format, array $context, ?array $attributesMetadata, ?ClassMetadataInterface $classMetadata): array
    {
        if (null === $attributeValue && ($context[self::SKIP_NULL_VALUES] ?? $this->defaultContext[self::SKIP_NULL_VALUES] ?? false)) {
            return $data;
        }

        if (null !== $classMetadata && null !== $serializedPath = ($attributesMetadata[$attribute] ?? null)?->getSerializedPath()) {
            $propertyAccessor = PropertyAccess::createPropertyAccessor();
            if ($propertyAccessor->isReadable($data, $serializedPath) && null !== $propertyAccessor->getValue($data, $serializedPath)) {
                throw new LogicException(\sprintf('The element you are trying to set is already populated: "%s".', (string) $serializedPath));
            }
            $propertyAccessor->setValue($data, $serializedPath, $attributeValue);

            return $data;
        }

        if ($this->nameConverter) {
            $attribute = $this->nameConverter->normalize($attribute, $class, $format, $context);
        }

        $data[$attribute] = $attributeValue;

        return $data;
    }

    /**
     * Is the max depth reached for the given attribute?
     *
     * @param AttributeMetadataInterface[] $attributesMetadata
     */
    private function isMaxDepthReached(array $attributesMetadata, string $class, string $attribute, array &$context): bool
    {
        if (!($enableMaxDepth = $context[self::ENABLE_MAX_DEPTH] ?? $this->defaultContext[self::ENABLE_MAX_DEPTH] ?? false)
            || !isset($attributesMetadata[$attribute]) || null === $maxDepth = $attributesMetadata[$attribute]?->getMaxDepth()
        ) {
            return false;
        }

        $keyClass = $class;
        if ($this->classMetadataFactory) {
            while (false !== $parent = get_parent_class($keyClass)) {
                $parentAttributes = $this->classMetadataFactory->getMetadataFor($parent)->getAttributesMetadata();
                if (($parentAttributes[$attribute] ?? null)?->getMaxDepth() !== $maxDepth) {
                    break;
                }
                $keyClass = $parent;
            }
        }

        $key = \sprintf(self::DEPTH_KEY_PATTERN, $keyClass, $attribute);
        if (!isset($context[$key])) {
            $context[$key] = 1;

            return false;
        }

        if ($context[$key] === $maxDepth) {
            return true;
        }

        ++$context[$key];

        return false;
    }

    /**
     * Overwritten to update the cache key for the child.
     *
     * We must not mix up the attribute cache between parent and children.
     *
     * @internal
     */
    protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
    {
        $context = parent::createChildContext($parentContext, $attribute, $format);
        if ($context['cache_key'] ?? false) {
            $context['cache_key'] .= '-'.$attribute;
        } elseif (false !== ($context['cache_key'] ?? null)) {
            $context['cache_key'] = $this->getCacheKey($format, $context);
        }

        return $context;
    }

    protected function getAllowedAttributes(string|object $classOrObject, array $context, bool $attributesAsString = false)
    {
        if (false === $allowedAttributes = parent::getAllowedAttributes($classOrObject, $context, $attributesAsString)) {
            return false;
        }

        if (null !== $this->classDiscriminatorResolver) {
            if (null !== $discriminatorMapping = $this->classDiscriminatorResolver->getMappingForMappedObject($classOrObject)) {
                $allowedAttributes[] = $attributesAsString ? $discriminatorMapping->getTypeProperty() : new AttributeMetadata($discriminatorMapping->getTypeProperty());
            }
        }

        return $allowedAttributes;
    }

    /**
     * Tells whether the attribute holds the type of a discriminator map the class takes part in.
     *
     * @internal
     */
    protected function isDiscriminatorTypeProperty(object|string $classOrObject, string $attribute): bool
    {
        if (null === $this->classDiscriminatorResolver) {
            return false;
        }

        $class = \is_object($classOrObject) ? $classOrObject::class : $classOrObject;

        if (!isset($this->typePropertiesCache[$class])) {
            $typeProperties = [];

            if (null !== $mapping = $this->classDiscriminatorResolver->getMappingForMappedObject($classOrObject)) {
                $typeProperties[$mapping->getTypeProperty()] = true;
            }

            // getMappingForMappedObject() returns the innermost map only, while nested maps read one type property per level
            foreach ([$class => $class] + class_parents($class) + class_implements($class) as $mappedClass) {
                if (null !== $mapping = $this->classDiscriminatorResolver->getMappingForClass($mappedClass)) {
                    $typeProperties[$mapping->getTypeProperty()] = true;
                }
            }

            $this->typePropertiesCache[$class] = $typeProperties;
        }

        return isset($this->typePropertiesCache[$class][$attribute]);
    }

    /**
     * Builds the cache key for the attributes cache.
     *
     * The key must be different for every option in the context that could change which attributes should be handled.
     */
    private function getCacheKey(?string $format, array $context): bool|string
    {
        foreach ($context[self::EXCLUDE_FROM_CACHE_KEY] ?? $this->defaultContext[self::EXCLUDE_FROM_CACHE_KEY] as $key) {
            unset($context[$key]);
        }
        unset($context[self::EXCLUDE_FROM_CACHE_KEY]);
        unset($context[self::OBJECT_TO_POPULATE]);
        unset($context['cache_key']); // avoid artificially different keys
        unset($context['not_normalizable_value_exceptions']); // grows with every collected error
        unset($context['debug_trace_id']); // unique per call when the serializer is traced
        unset($context['_union_work']); // changes while the types of a union are tried
        unset($context['deserialization_path']); // differs for each item of a collection

        try {
            return hash('xxh128', $format.serialize([
                'context' => $context,
                'ignored' => $context[self::IGNORED_ATTRIBUTES] ?? $this->defaultContext[self::IGNORED_ATTRIBUTES],
            ]));
        } catch (\Exception) {
            // The context cannot be serialized, skip the cache
            return false;
        }
    }

    /**
     * Returns all attributes with a SerializedPath attribute and the respective path.
     */
    private function getNestedAttributes(string $class): array
    {
        if (!$this->classMetadataFactory?->hasMetadataFor($class)) {
            return [];
        }

        $properties = [];
        $serializedPaths = [];
        $classMetadata = $this->classMetadataFactory->getMetadataFor($class);
        foreach ($classMetadata->getAttributesMetadata() as $name => $metadata) {
            if (!$serializedPath = $metadata->getSerializedPath()) {
                continue;
            }
            $pathIdentifier = implode(',', $serializedPath->getElements());
            if (isset($serializedPaths[$pathIdentifier])) {
                throw new LogicException(\sprintf('Duplicate serialized path: "%s" used for properties "%s" and "%s".', $pathIdentifier, $serializedPaths[$pathIdentifier], $name));
            }
            $serializedPaths[$pathIdentifier] = $name;
            $properties[$name] = $serializedPath;
        }

        return $properties;
    }

    private function removeNestedValue(array $path, array $data): array
    {
        $element = array_shift($path);
        if (!$path || !$data[$element] || !$data[$element] = $this->removeNestedValue($path, $data[$element])) {
            unset($data[$element]);
        }

        return $data;
    }

    /**
     * @return class-string
     */
    private function getMappedClass(array $data, string $class, ?string $format, array $context): string
    {
        if (null !== $object = $this->extractObjectToPopulate($class, $context, self::OBJECT_TO_POPULATE)) {
            $resolvedClass = ($this->objectClassResolver)($object);

            if (!$object instanceof $resolvedClass) {
                // instantiateObject() populates the object only when it's an instance of the returned class
                return $object::class;
            }

            // Doctrine proxies declare public properties that the proxied class doesn't have
            return $object::class === $resolvedClass && $object instanceof DoctrineProxy ? get_parent_class($object) : $resolvedClass;
        }

        if (!$mapping = $this->classDiscriminatorResolver?->getMappingForClass($class)) {
            return $class;
        }

        $typeKey = $this->nameConverter?->normalize($mapping->getTypeProperty(), $class, $format, $context) ?? $mapping->getTypeProperty();

        if (null === $type = $data[$typeKey] ?? $data[$mapping->getTypeProperty()] ?? null) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Type property "%s" not found for the abstract object "%s".', $mapping->getTypeProperty(), $class), null, ['string'], isset($context['deserialization_path']) ? $context['deserialization_path'].'.'.$mapping->getTypeProperty() : $mapping->getTypeProperty(), false);
        }

        if (null === $mappedClass = $mapping->getClassForType($type)) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type "%s" is not a valid value.', $type), $type, ['string'], isset($context['deserialization_path']) ? $context['deserialization_path'].'.'.$mapping->getTypeProperty() : $mapping->getTypeProperty(), true);
        }

        return $mappedClass;
    }
}
