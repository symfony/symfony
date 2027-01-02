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
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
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
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorMapping;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException as TypeInfoInvalidArgumentException;
use Symfony\Component\TypeInfo\Exception\LogicException as TypeInfoLogicException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\IntersectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectShapeType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\TemplateType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\Type\WrappingTypeInterface;
use Symfony\Component\TypeInfo\TypeContext\TypeContext;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeResolver\ReflectionTypeResolver;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;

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
     * While denormalizing, we can verify that type matches.
     *
     * You can disable this by setting this flag to true.
     */
    public const DISABLE_TYPE_ENFORCEMENT = 'disable_type_enforcement';

    /**
     * While denormalizing, convert scalar types to the expected type.
     *
     * If not defined, it will be enabled for XML and CSV format, because all basic datatypes are represented as strings.
     * The default is computed once from the outermost $format and then propagated to child contexts. Set the key
     * explicitly to opt in or out independently of $format.
     */
    public const ENABLE_TYPE_CONVERSION = 'enable_type_conversion';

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

    protected ?ClassDiscriminatorResolverInterface $classDiscriminatorResolver;

    /**
     * @var array<string, Type|false>
     */
    private array $typeCache = [];
    /**
     * @var array<string, array{string, string}|false>
     */
    private array $propertyPathTargets = [];
    private array $attributesCache = [];
    private array $typePropertiesCache = [];
    private array $discriminatorTypesCache = [];
    private ?TypeContextFactory $typeContextFactory = null;
    private ?PropertyAccessorInterface $nestedAttributesReader = null;
    private ?PropertyAccessor $serializedPathWriter = null;
    private readonly \Closure $objectClassResolver;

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

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return \is_object($data) && !$data instanceof \Traversable;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $context['_read_attributes'] = true;

        if (!isset($context['cache_key'])) {
            $context['cache_key'] = $this->getCacheKey($format, $context);
        }

        $this->validateCallbackContext($context);

        if ($this->isCircularReference($data, $context)) {
            return $this->handleCircularReference($data, $format, $context);
        }

        $normalizedData = $unwrappedKeys = [];
        $stack = [];
        $attributeContexts = [];
        $attributes = $this->getAttributes($data, $format, $context);
        $class = ($this->objectClassResolver)($data);
        $attributesMetadata = $this->classMetadataFactory?->getMetadataFor($class)->getAttributesMetadata();
        if (isset($context[self::MAX_DEPTH_HANDLER])) {
            $maxDepthHandler = $context[self::MAX_DEPTH_HANDLER];
            if (!\is_callable($maxDepthHandler)) {
                throw new InvalidArgumentException(\sprintf('The "%s" given in the context is not callable.', self::MAX_DEPTH_HANDLER));
            }
        } else {
            $maxDepthHandler = $this->defaultContext[self::MAX_DEPTH_HANDLER] ?? null;
        }
        $maxDepthEnabled = null !== $attributesMetadata && ($context[self::ENABLE_MAX_DEPTH] ?? $this->defaultContext[self::ENABLE_MAX_DEPTH] ?? false);
        $discriminatorTypes = $this->getDiscriminatorTypes($data);

        foreach ($attributes as $attribute) {
            $maxDepthReached = false;
            if ($maxDepthEnabled && ($maxDepthReached = $this->isMaxDepthReached($attributesMetadata, $class, $attribute, $context)) && !$maxDepthHandler) {
                continue;
            }

            $attributeContext = $this->getAttributeNormalizationContext($data, $attribute, $context);

            try {
                $attributeValue = \array_key_exists($attribute, $discriminatorTypes)
                    ? $discriminatorTypes[$attribute]
                    : $this->getAttributeValue($data, $attribute, $format, $attributeContext);
            } catch (UninitializedPropertyException $e) {
                if ($context[self::SKIP_UNINITIALIZED_VALUES] ?? $this->defaultContext[self::SKIP_UNINITIALIZED_VALUES] ?? true) {
                    continue;
                }
                throw $e;
            }

            if ($maxDepthReached) {
                $attributeValue = $maxDepthHandler($attributeValue, $data, $attribute, $format, $attributeContext);
            }

            $stack[$attribute] = $this->applyCallbacks($attributeValue, $data, $attribute, $format, $attributeContext);
            $attributeContexts[$attribute] = $attributeContext;
        }

        $groups = null !== $attributesMetadata ? $this->getGroups($context) : [];

        $externalTypes = [];
        foreach ($stack as $attribute => $attributeValue) {
            // with max depth, the contexts of the first loop miss the depth counters of the attributes that follow them
            $attributeContext = $maxDepthEnabled ? $this->getAttributeNormalizationContext($data, $attribute, $context) : $attributeContexts[$attribute];

            if (!$this->serializer instanceof NormalizerInterface) {
                if (null === $attributeValue || \is_scalar($attributeValue)) {
                    $this->updateData($normalizedData, $unwrappedKeys, $attribute, $attributeValue, $class, $format, $context, $attributeContext, $attributesMetadata, $groups);
                    continue;
                }
                throw new LogicException(\sprintf('Cannot normalize attribute "%s" because the injected serializer is not a normalizer.', $attribute));
            }

            $childContext = $this->createChildContext($attributeContext, $attribute, $format);
            $externalName = $this->getExternalDiscriminatorName($childContext);
            unset($childContext[self::EXTERNAL_DISCRIMINATOR]);
            $normalizedValue = $this->serializer->normalize($attributeValue, $format, $childContext);

            if (null !== $externalName) {
                $externalKey = $this->nameConverter?->normalize($externalName, $class, $format, $context) ?? $externalName;
                $attributeType = $this->getType($class, $attribute);
                $mapping = null !== $attributeType ? $this->getExternalDiscriminatorTypeAndMapping($attributeType, $attribute)[1] : null;
                if (null === $mapping && \is_object($attributeValue) && !$attributeValue instanceof \Traversable) {
                    $mapping = $this->classDiscriminatorResolver?->getMappingForMappedObject($attributeValue);
                }

                if (null !== $attributeValue && (null === $mapping || (!\is_object($attributeValue) && !\is_array($attributeValue)))) {
                    throw new InvalidArgumentException(\sprintf('The "%s" attribute requires a discriminator mapping when using "%s".', $attribute, self::EXTERNAL_DISCRIMINATOR));
                }

                if (null !== $attributeValue && null !== $mapping && \is_array($normalizedValue)) {
                    $collection = is_iterable($attributeValue);
                    $typeProperty = $mapping->getTypeProperty();
                    $keys = [];
                    foreach ($mapping->getTypesMapping() as $type => $mappedClass) {
                        $payloadClass = $collection ? $mappedClass : ($this->objectClassResolver)($attributeValue);
                        $key = $this->nameConverter?->normalize($typeProperty, $payloadClass, $format, $childContext) ?? $typeProperty;
                        $keys[$key][$type] = true;
                    }

                    if ($collection) {
                        foreach ($normalizedValue as &$item) {
                            $this->moveExternalDiscriminator($item, $keys, $externalKey, $externalTypes, $childContext);
                        }
                        unset($item);
                    } else {
                        $this->moveExternalDiscriminator($normalizedValue, $keys, $externalKey, $externalTypes, $childContext);
                    }
                }
            }

            $this->updateData($normalizedData, $unwrappedKeys, $attribute, $normalizedValue, $class, $format, $context, $attributeContext, $attributesMetadata, $groups);
        }

        if ($externalTypes) {
            $normalizedData = array_replace($normalizedData, $externalTypes);
        }

        $preserveEmptyObjects = $context[self::PRESERVE_EMPTY_OBJECTS] ?? $this->defaultContext[self::PRESERVE_EMPTY_OBJECTS] ?? false;
        if ($preserveEmptyObjects && !$normalizedData) {
            return new \ArrayObject();
        }

        return $normalizedData;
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
     *
     * @param array<string, string>|null $foldedAttributes The declared attributes by folded name, computed when a key first needs them
     */
    private function getAttributeForMetadata(string $class, string $attribute, array $context, ?array &$foldedAttributes): string
    {
        $attributesMetadata = $this->classMetadataFactory?->getMetadataFor($class)->getAttributesMetadata() ?? [];

        if (isset($attributesMetadata[$attribute]) || isset($context[self::CALLBACKS][$attribute]) || isset($this->defaultContext[self::CALLBACKS][$attribute])) {
            return $attribute;
        }

        if (null === $foldedAttributes) {
            $foldedAttributes = [];
            foreach ($attributesMetadata + ($context[self::CALLBACKS] ?? []) + ($this->defaultContext[self::CALLBACKS] ?? []) as $declaredAttribute => $v) {
                $foldedAttributes[strtolower(str_replace(['_', ' '], '', $declaredAttribute))] ??= (string) $declaredAttribute;
            }
        }

        return $foldedAttributes[strtolower(str_replace(['_', ' '], '', $attribute))] ?? $attribute;
    }

    protected function instantiateObject(array &$data, string $class, array &$context, \ReflectionClass $reflectionClass, array|bool $allowedAttributes, ?string $format = null): object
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

        $attributes = array_merge(array_keys($this->getDiscriminatorTypes($object)), $this->extractAttributes($object, $format, $context));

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
    abstract protected function extractAttributes(object $object, ?string $format = null, array $context = []): array;

    /**
     * Gets the attribute value.
     *
     * @throws UninitializedPropertyException When the attribute exists but is not initialized on the object
     */
    abstract protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed;

    public function reset(): void
    {
        $this->attributesCache = [];
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return class_exists($type) || (interface_exists($type, false) && null !== $this->classDiscriminatorResolver?->getMappingForClass($type));
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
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

        // the key and value types describe the collection holding this object, not its attributes
        unset($context['key_type'], $context['value_type']);

        // an empty element can stand for null, other scalars go to the "#" key
        if (XmlEncoder::FORMAT === $format && !\is_array($data) && ('' !== $data || !($context['_union_member'] ?? false))) {
            $data = ['#' => $data];
        } elseif (isset($context['_union_member']) && !\is_array($data) && !\is_object($data)) {
            throw new UnsupportedException(\sprintf('Data expected to be an array or an object to denormalize "%s" as a member of a union type, "%s" given.', $type, get_debug_type($data)));
        }

        unset($context['_union_member']);

        $context[self::ENABLE_TYPE_CONVERSION] ??= XmlEncoder::FORMAT === $format || CsvEncoder::FORMAT === $format;

        $normalizedData = $this->prepareForDenormalization($data);
        $extraAttributes = [];

        if (isset($context['_union_work'])) {
            ++$context['_union_work'][0];
            $context['_union_work'][1] += 1 + \count($normalizedData);
        }

        if (isset($context['_external_discriminator']) && $type !== ($context['_external_discriminator']['class'] ?? null)) {
            unset($context['_external_discriminator']);
        }

        $mappedClass = $this->getMappedClass($normalizedData, $type, $format, $context);
        $external = $context['_external_discriminator'] ?? null;
        unset($context['_external_discriminator']);

        // the parent normalizer passes the generic type of this object so that its template types can be resolved
        $templateTypes = $this->getTemplateTypes($mappedClass, $context['generic_type'] ?? null);
        unset($context['generic_type']);
        if ($templateTypes) {
            $context['template_types'] = $templateTypes;
        } else {
            unset($context['template_types']);
        }

        $nestedAttributes = $this->getNestedAttributes($mappedClass, $context);
        $nestedData = $originalNestedData = [];
        $propertyAccessor = $nestedAttributes ? $this->nestedAttributesReader ??= PropertyAccess::createPropertyAccessorBuilder()->enableExceptionOnInvalidIndex()->getPropertyAccessor() : null;
        foreach ($nestedAttributes as $property => $serializedPath) {
            if ($this->isNestedValueMissing($serializedPath, $normalizedData)) {
                continue;
            }

            try {
                $value = $propertyAccessor->getValue($normalizedData, $serializedPath);
                $convertedProperty = $this->nameConverter ? $this->nameConverter->normalize($property, $mappedClass, $format, $context) : $property;
                $nestedData[$convertedProperty] = $value;
                $originalNestedData[$property] = $value;
                $normalizedData = $this->removeNestedValue($serializedPath->getElements(), $normalizedData);
            } catch (NoSuchIndexException) {
            } catch (UnexpectedTypeException $e) {
                $invalidPath = [];
                $invalidValue = $normalizedData;
                foreach ($serializedPath->getElements() as $element) {
                    $invalidPath[] = $element;
                    $invalidValue = $invalidValue[$element] ?? null;
                    if (!\is_array($invalidValue)) {
                        break;
                    }
                }

                if (!($context[self::SKIP_INVALID_ATTRIBUTES] ?? $this->defaultContext[self::SKIP_INVALID_ATTRIBUTES] ?? false)) {
                    $path = '['.implode('][', $invalidPath).']';
                    $exception = NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The value at path "%s" must be an array ("%s" given).', $path, get_debug_type($invalidValue)), $invalidValue, ['array'], ($context['deserialization_path'] ?? '').$path, true, 0, $e);
                    if (!isset($context['not_normalizable_value_exceptions'])) {
                        throw $exception;
                    }

                    $context['not_normalizable_value_exceptions'][] = $exception;
                }

                $normalizedData = $this->removeNestedValue($invalidPath, $normalizedData);
            }
        }

        // Nested discriminator maps pick the class one level at a time
        $visitedClasses = [$mappedClass => true];
        while (!isset($visitedClasses[$nextClass = $this->getMappedClass($nestedData ? $nestedData + $normalizedData : $normalizedData, $mappedClass, $format, $context)])) {
            $visitedClasses[$nextClass] = true;
            $mappedClass = $nextClass;
        }

        /** @var string[]|false $allowedAttributes */
        $allowedAttributes = $this->getAllowedAttributes($mappedClass, $context, true);
        $excludedTypeProperties = [];

        if (false !== $allowedAttributes && null !== $this->classDiscriminatorResolver) {
            $typeProperties = array_keys($this->getDiscriminatorTypes($mappedClass));

            foreach ([$mappedClass => $mappedClass] + class_parents($mappedClass) + class_implements($mappedClass) as $declaringClass) {
                if (is_a($declaringClass, $type, true) && null !== $mapping = $this->classDiscriminatorResolver->getMappingForClass($declaringClass)) {
                    $allowedAttributes[] = $typeProperties[] = $mapping->getTypeProperty();
                }
            }

            // A type property is read to pick the class, but it's written only when the metadata of the class and the context allow it
            $groups = $this->getGroups($context);
            $ignoredGroups = $this->getIgnoredGroups($context);
            // as in getAllowedAttributes(), ungrouped attributes belong to the synthesized groups
            $defaultGroups = ($context[self::ENABLE_DEFAULT_GROUPS] ?? $this->defaultContext[self::ENABLE_DEFAULT_GROUPS] ?? false) ? ['Default', (false !== $nsSep = strrpos($mappedClass, '\\')) ? substr($mappedClass, $nsSep + 1) : $mappedClass] : [];

            if ($defaultGroups && array_intersect($groups, $defaultGroups)) {
                $groups = array_merge($groups, $defaultGroups);
            }

            // The type property doesn't pick the class of an existing object, so it needs a group like the other attributes
            $isGroupRequired = null !== $this->extractObjectToPopulate($type, $context, self::OBJECT_TO_POPULATE);

            foreach ($typeProperties as $typeProperty) {
                $attributeMetadata = $this->getAttributeMetadata($mappedClass, $typeProperty);
                $attributeGroups = $attributeMetadata?->getGroups() ?: $defaultGroups;

                if (!$this->isAllowedAttribute($mappedClass, $typeProperty, $format, $context)
                    || ($attributeMetadata && ($attributeMetadata->isIgnored() || ($ignoredGroups && array_intersect($attributeGroups, $ignoredGroups))))
                    || ($groups && ($isGroupRequired || ($attributeMetadata && $attributeGroups)) && !array_intersect(array_merge($attributeGroups, ['*']), $groups))
                ) {
                    $excludedTypeProperties[$typeProperty] = true;
                }
            }

            $allowedAttributes = array_diff($allowedAttributes, array_keys($excludedTypeProperties));
        }

        $allowedAttributesMap = false === $allowedAttributes ? null : array_flip($allowedAttributes);
        if ($unwrappedProperties = $this->wrapPrefixedFields($normalizedData, $extraAttributes, $mappedClass, $allowedAttributesMap, $format, $context)) {
            $context['_unwrapped_properties'] = $unwrappedProperties;
        }

        // A property populated from a path can have the same name as a flat input field.
        $normalizedData = $nestedData + $normalizedData;

        if (($external['present'] ?? false)
            && (\is_string($external['value']) || $external['value'] instanceof \Stringable)
            && null !== ($typeProperty = $this->classDiscriminatorResolver?->getMappingForClass($type)?->getTypeProperty())
            && null !== $this->getDeclaredAttribute($mappedClass, $typeProperty)
        ) {
            $typeKey = $this->nameConverter?->normalize($typeProperty, $mappedClass, $format, $context) ?? $typeProperty;
            $normalizedData[$typeKey] = (string) $external['value'];
        }

        $originalNormalizedData = $normalizedData;
        unset($context['_denormalized_constructor_arguments']);
        $object = $this->instantiateObject($normalizedData, $mappedClass, $context, new \ReflectionClass($mappedClass), $allowedAttributes, $format);
        unset($context['template_types']);
        $resolvedClass = ($this->objectClassResolver)($object);
        $skipInvalidAttributes = $context[self::SKIP_INVALID_ATTRIBUTES] ?? $this->defaultContext[self::SKIP_INVALID_ATTRIBUTES] ?? false;

        // the arguments of a constructor that failed are denormalized already
        $denormalizedArguments = $context['_denormalized_constructor_arguments'] ?? [];
        unset($context['_denormalized_constructor_arguments']);

        $foldedAttributes = null;

        foreach ($normalizedData as $attribute => $value) {
            if (isset($context['_max_collected_denormalization_errors']) && \count($context['not_normalizable_value_exceptions'] ?? []) + \count($context['extra_attributes_exceptions'] ?? []) >= $context['_max_collected_denormalization_errors']) {
                break;
            }

            $convertedKey = null;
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
                        && (false === $allowedAttributes || isset($allowedAttributesMap[$attribute]))
                    ) {
                        // Input was in wrong format (e.g., camelCase when snake_case expected)
                        $extraAttributes[] = $notConverted;

                        continue;
                    }

                    if (\array_key_exists($normalizedAttribute, $originalNormalizedData)) {
                        // The key matching the serialized name is more specific, it wins over the one matching the property name
                        continue;
                    }

                    // In 9.0, skip the key like any other unknown one: report it as extra when extra attributes are not allowed, ignore it otherwise
                    $convertedKey = $normalizedAttribute;
                }
            }

            if ((false !== $allowedAttributes && !isset($allowedAttributesMap[$attribute])) || !$this->isAllowedAttribute($resolvedClass, $attribute, $format, $context)) {
                if (!($context[self::ALLOW_EXTRA_ATTRIBUTES] ?? $this->defaultContext[self::ALLOW_EXTRA_ATTRIBUTES]) && !isset($excludedTypeProperties[$attribute])) {
                    $extraAttributes[] = $attribute;
                }

                continue;
            }

            if (null !== $convertedKey) {
                trigger_deprecation('symfony/serializer', '8.2', 'Denormalizing the "%s" property of class "%s" from its PHP name is deprecated and the key will be ignored in 9.0, use the "%s" key instead.', $attribute, $resolvedClass, $convertedKey);
            }

            $declaredAttribute = $this->getAttributeForMetadata($resolvedClass, $attribute, $context, $foldedAttributes);
            $attributeContext = $this->withExternalDiscriminator($this->getAttributeDenormalizationContext($resolvedClass, $declaredAttribute, $context), $originalNormalizedData, $resolvedClass, $format, $context);
            if (!isset($context['_unwrapped_path'])) {
                // errors report the key as it was sent
                $attributeContext['deserialization_path'] = ($context['deserialization_path'] ?? false) ? $context['deserialization_path'].'.'.$attribute : $attribute;
            }
            $type = $this->getType($resolvedClass, $attribute);
            if (isset($attributeContext['_external_discriminator']) && null === $type) {
                throw new InvalidArgumentException(\sprintf('The "%s" attribute requires a discriminator mapping when using "%s".', $attribute, self::EXTERNAL_DISCRIMINATOR));
            }

            // normalizers without a type extractor may resolve types themselves and use the current value;
            // ObjectNormalizer doesn't use it untyped, and reading it could call any method named after the attribute
            if ((null !== $type || (null === $this->propertyTypeExtractor && !$this instanceof ObjectNormalizer)) && ($attributeContext[self::DEEP_OBJECT_TO_POPULATE] ?? $this->defaultContext[self::DEEP_OBJECT_TO_POPULATE] ?? false)) {
                $discriminatorMapping = $this->classDiscriminatorResolver?->getMappingForMappedObject($object);

                try {
                    $attributeContext[self::OBJECT_TO_POPULATE] = $attribute === $discriminatorMapping?->getTypeProperty()
                        ? $discriminatorMapping
                        : $this->getAttributeValue($object, $attribute, $format, $attributeContext);
                } catch (NoSuchPropertyException|NoSuchIndexException) {
                } catch (UninitializedPropertyException $e) {
                    if (!($context[self::SKIP_UNINITIALIZED_VALUES] ?? $this->defaultContext[self::SKIP_UNINITIALIZED_VALUES] ?? true)) {
                        throw $e;
                    }
                }
            }

            $target = $this->propertyPathTargets[$resolvedClass.'::'.$attribute] ?? [$resolvedClass, $attribute];

            if (null === $value && null !== $type && !$type->isNullable() && false !== $target && $this->isNullAllowed($target[0], $target[1])) {
                $type = null;
            }

            if (!$isDenormalized) {
                if (null !== $type) {
                    if ($templateTypes) {
                        $type = $this->replaceTemplateTypes($type, $templateTypes);
                    }

                    if (false !== $target) {
                        $type = $this->adaptTypeToWriteTarget($type, $target[0], $target[1], $attributeContext);
                    }

                    try {
                        $value = $this->validateAndDenormalize($type, $resolvedClass, $attribute, $value, $format, $attributeContext);
                    } catch (NotNormalizableValueException $exception) {
                        if ($skipInvalidAttributes) {
                            continue;
                        }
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
                if ($skipInvalidAttributes) {
                    continue;
                }
                if (isset($context['not_normalizable_value_exceptions'])) {
                    $context['not_normalizable_value_exceptions'][] = $exception;
                    continue;
                }
                throw $exception;
            }
        }

        if ($extraAttributes) {
            $externalKeys = [];
            $groups = $this->getGroups($context);
            foreach ($this->classMetadataFactory?->getMetadataFor($resolvedClass)->getAttributesMetadata() ?? [] as $attribute => $metadata) {
                if (!isset(($metadata->getDenormalizationContextForGroups($groups) + $context)[self::EXTERNAL_DISCRIMINATOR])) {
                    continue;
                }

                $attributeKey = $this->nameConverter?->normalize($attribute, $resolvedClass, $format, $context) ?? $attribute;
                if (!\array_key_exists($attributeKey, $originalNormalizedData)
                    || (false !== $allowedAttributes && !\in_array($attribute, $allowedAttributes, true))
                    || !$this->isAllowedAttribute($resolvedClass, $attribute, $format, $context)
                ) {
                    continue;
                }

                $attributeContext = $this->getAttributeDenormalizationContext($resolvedClass, $attribute, $context);
                if (null !== $name = $this->getExternalDiscriminatorName($attributeContext)) {
                    $key = $this->nameConverter?->normalize($name, $resolvedClass, $format, $context) ?? $name;
                    if (\array_key_exists($key, $originalNormalizedData)) {
                        $externalKeys[] = $name;
                        $externalKeys[] = $key;
                    }
                }
            }

            $extraAttributes = array_diff($extraAttributes, $externalKeys);
        }

        if ($extraAttributes && !(isset($context['extra_attributes_exceptions'], $context['_max_collected_denormalization_errors']) && \count($context['not_normalizable_value_exceptions'] ?? []) + \count($context['extra_attributes_exceptions']) >= $context['_max_collected_denormalization_errors'])) {
            [$path, $prefix] = $context['_unwrapped_path'] ?? [$context['deserialization_path'] ?? '', ''];
            $extraAttributeException = new ExtraAttributesException(\array_map(static fn (string $extraAttribute) => PropertyPath::append($path, $prefix.$extraAttribute), $extraAttributes));
            if (!isset($context['extra_attributes_exceptions'])) {
                throw $extraAttributeException;
            }
            $context['extra_attributes_exceptions'][] = $extraAttributeException;
        }

        return $object;
    }

    /**
     * @throws NotNormalizableValueException When the value cannot be assigned to the attribute (e.g. type mismatch)
     */
    abstract protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void;

    /**
     * Validates the submitted data and denormalizes it.
     *
     * @throws NotNormalizableValueException
     * @throws ExtraAttributesException
     * @throws MissingConstructorArgumentsException
     * @throws LogicException
     */
    private function validateAndDenormalize(Type $type, string $currentClass, string $attribute, mixed $data, ?string $format, array $context): mixed
    {
        if (isset($context['_external_discriminator'])) {
            [$context['_external_discriminator']['class']] = $this->getExternalDiscriminatorTypeAndMapping($type, $attribute);
        }

        if ($type instanceof BuiltinType && match ($type->getTypeIdentifier()) {
            TypeIdentifier::INT => \is_int($data),
            TypeIdentifier::FLOAT => \is_float($data),
            TypeIdentifier::STRING => \is_string($data),
            TypeIdentifier::BOOL => \is_bool($data),
            default => false,
        }) {
            return $data;
        }

        $expectedTypes = [];

        while ($type instanceof TemplateType) {
            $type = $type->getWrappedType();
        }

        $types = [];
        $queue = [$type];
        while ($candidate = array_shift($queue)) {
            if ($candidate instanceof TemplateType) {
                array_unshift($queue, $candidate->getWrappedType());
                continue;
            }

            if ($candidate instanceof UnionType) {
                array_unshift($queue, ...$candidate->getTypes());
                continue;
            }

            $types[] = $candidate;
        }

        $e = null;
        $extraAttributesException = null;
        $missingConstructorArgumentsException = null;
        $filterBoolFailed = false;
        $enforceTypes = !($context[self::DISABLE_TYPE_ENFORCEMENT] ?? $this->defaultContext[self::DISABLE_TYPE_ENFORCEMENT] ?? false);

        $originalData = $data;
        $isUnionType = \count($types) > ($type instanceof NullableType ? 2 : 1);
        $failedMember = null;
        $work = $start = null;
        $redo = 0;
        if ($isUnionType) {
            // These counters are shared with the nested values. They count the denormalized objects, their size,
            // the size that other types of a union denormalized again, and the types that were skipped.
            $work = &$context['_union_work'];
            $start = $work = $work ?? [0, 0, 0, 0];

            if (\is_array($data)) {
                $shapes = array_filter($types, static fn (Type $t): bool => $t instanceof ArrayShapeType);
                $otherShapes = array_filter($shapes, static fn (ArrayShapeType $t): bool => !self::hasKeysOfShape($t, $data));

                if (\count($otherShapes) < \count($shapes)) {
                    // the other shapes are tried after the ones that have the keys of the data
                    $types = array_diff_key($types, $otherShapes) + $otherShapes;
                }
            }
        }
        foreach ($types as $t) {
            // each type of a union gets the data as given, not as changed for the previous type
            $data = $originalData;

            if (null === $data && $type->isNullable()) {
                return null;
            }

            $attempt = $work;
            // A type is skipped when a nested union skipped one, or when too many nested values were denormalized again
            $skip = $redo && ($work[3] > $start[3] || $work[2] - $start[2] > max(self::MAX_UNION_REDO_RATIO, \count($types)) * ($work[1] - $start[1] - $work[2] + $start[2]));

            $shapeType = $t instanceof ArrayShapeType && self::hasTypePerKey($t) ? $t : null;
            $collectionKeyType = $collectionValueType = null;
            $isList = false;
            if ($t instanceof CollectionType) {
                $collectionKeyType = $t->getCollectionKeyType();
                $collectionValueType = $t->getCollectionValueType();
                $isList = $t->isList();
            }

            $genericType = self::findGenericType($t);
            while ($t instanceof WrappingTypeInterface) {
                $t = $t->getWrappedType();
            }

            if ($t instanceof IntersectionType) {
                if (\is_object($data)) {
                    $matchesIntersection = true;
                    foreach ($t->getTypes() as $intersectedType) {
                        if (!$intersectedType instanceof ObjectType || !is_a($data, $intersectedType->getClassName())) {
                            $matchesIntersection = false;
                            break;
                        }
                    }

                    if ($matchesIntersection) {
                        return $data;
                    }
                }

                $expectedTypes[(string) $t] = true;
                continue;
            }

            // the class of a collection of known elements, e.g. "Collection" for "Collection<int, User>", is built from the elements once they are denormalized
            $collectionClass = null !== $collectionValueType && $t instanceof ObjectType && !$collectionValueType->isIdentifiedBy(TypeIdentifier::MIXED) ? $t->getClassName() : null;

            // Fix a collection that contains the only one element
            // This is special to xml format only
            // An array with non-int keys is such an element only when the collection accepts int keys, and either rejects string keys or accepts array or object elements
            if ('xml' === $format && $collectionValueType && (!\is_array($data) || (!\is_int(key($data)) && $collectionKeyType->isIdentifiedBy(TypeIdentifier::INT) && (!$collectionKeyType->isIdentifiedBy(TypeIdentifier::STRING) || $collectionValueType->isIdentifiedBy(TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE, TypeIdentifier::OBJECT)))) && !$collectionValueType->isIdentifiedBy(TypeIdentifier::MIXED)) {
                $data = '' === $data ? [] : [$data];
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
                $typeIdentifier = $t->getTypeIdentifier();
                if (\is_string($data) && ($context[self::ENABLE_TYPE_CONVERSION] ?? $this->defaultContext[self::ENABLE_TYPE_CONVERSION] ?? false)) {
                    if ('' === $data) {
                        if (TypeIdentifier::ARRAY === $typeIdentifier) {
                            return [];
                        }

                        if (TypeIdentifier::STRING === $typeIdentifier) {
                            return '';
                        }
                    }

                    switch ($typeIdentifier) {
                        case TypeIdentifier::BOOL:
                            // according to https://www.w3.org/TR/xmlschema-2/#boolean, valid representations are "false", "true", "0" and "1"
                            if ('false' === $data || '0' === $data) {
                                $data = false;
                            } elseif ('true' === $data || '1' === $data) {
                                $data = true;
                            } elseif ($context[self::FILTER_BOOL] ?? false) {
                                // defer to the FILTER_BOOL handling below, which accepts more representations (e.g. "on"/"off")
                                break;
                            } elseif ($enforceTypes) {
                                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be bool ("%s" given).', $attribute, $currentClass, $data), $data, [Type::bool()], $context['deserialization_path'] ?? null);
                            }
                            break;
                        case TypeIdentifier::INT:
                            if (ctype_digit(isset($data[0]) && '-' === $data[0] ? substr($data, 1) : $data) && \is_int($data + 0)) {
                                $data = (int) $data;
                            } elseif ($enforceTypes) {
                                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be int ("%s" given).', $attribute, $currentClass, $data), $data, [Type::int()], $context['deserialization_path'] ?? null);
                            }
                            break;
                        case TypeIdentifier::FLOAT:
                            if (is_numeric($data)) {
                                if ($type->isIdentifiedBy(TypeIdentifier::INT) && ctype_digit(ltrim($data, '-')) && \is_int($data + 0)) {
                                    // an integer string goes to the int member of the union, like a JSON integer
                                    continue 2;
                                }

                                return (float) $data;
                            }

                            $data = match ($data) {
                                'NaN' => \NAN,
                                'INF' => \INF,
                                '-INF' => -\INF,
                                default => $enforceTypes ? throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be float ("%s" given).', $attribute, $currentClass, $data), $data, [Type::float()], $context['deserialization_path'] ?? null) : $data,
                            };
                            break;
                    }
                }

                if (is_numeric($data) && XmlEncoder::FORMAT === $format) {
                    // encoder parsed them wrong, so they might need to be transformed back
                    switch ($typeIdentifier) {
                        case TypeIdentifier::STRING:
                            return (string) $data;
                        case TypeIdentifier::FLOAT:
                            if (\is_int($data) && $type->isIdentifiedBy(TypeIdentifier::INT)) {
                                continue 2;
                            }

                            return (float) $data;
                    }
                }

                if ($isList && \is_array($data) && !array_is_list($data)) {
                    // In 9.0, throw a NotNormalizableValueException instead of triggering a deprecation:
                    // throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be a list ("%s" given).', $attribute, $currentClass, get_debug_type($data)), $data, [Type::list()], $context['deserialization_path'] ?? null);
                    trigger_deprecation('symfony/serializer', '8.2', 'Denormalizing an array that is not a list into the "%s" property of class "%s" is deprecated.', $attribute, $currentClass);
                }

                if ($shapeType = \is_array($data) ? $shapeType : null) {
                    $class = null;
                } elseif ($collectionValueBaseType = $collectionValueType) {
                    try {
                        while ($collectionValueBaseType instanceof WrappingTypeInterface) {
                            $collectionValueBaseType = $collectionValueBaseType->getWrappedType();
                        }
                    } catch (TypeInfoLogicException) {
                        $collectionValueBaseType = Type::mixed();
                    }

                    if ($collectionValueBaseType instanceof ObjectType) {
                        $typeIdentifier = TypeIdentifier::OBJECT;
                        $class = $collectionValueBaseType->getClassName().'[]';
                        $context['key_type'] = $collectionKeyType;
                        $context['value_type'] = $collectionValueType;
                        $genericType = self::findGenericType($collectionValueType);
                    } elseif ($collectionValueBaseType instanceof UnionType) {
                        if (!\is_array($data)) {
                            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be one of "array" ("%s" given).', $attribute, $currentClass, get_debug_type($data)), $data, [Type::array()], $context['deserialization_path'] ?? null);
                        }

                        if ($skip) {
                            ++$work[3];
                            $expectedTypes[$typeIdentifier->value] = true;

                            continue;
                        }

                        $keyTypeIdentifiers = \array_map('strval', $collectionKeyType instanceof UnionType ? $collectionKeyType->getTypes() : [$collectionKeyType]);

                        $result = [];

                        foreach ($data as $key => $value) {
                            $childContext = $this->createChildContext($context, $attribute, $format);
                            $childContext['deserialization_path'] = ($context['deserialization_path'] ?? false) ? \sprintf('%s[%s]', $context['deserialization_path'], $key) : "[$key]";

                            if (!$collectionKeyType->accepts($key)) {
                                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the key "%s" must be "%s" ("%s" given).', $key, implode('", "', $keyTypeIdentifiers), get_debug_type($key)), $key, $keyTypeIdentifiers, $childContext['deserialization_path'], true);
                            }

                            // the wrapped type is passed on so that a nullable element type keeps accepting null
                            $result[$key] = $this->validateAndDenormalize(
                                $collectionValueType,
                                $currentClass,
                                $attribute,
                                $value,
                                $format,
                                $childContext
                            );
                        }

                        if ($redo) {
                            $work[2] += min($redo, $work[1] - $attempt[1] - $work[2] + $attempt[2]);
                        }

                        return $this->buildCollection($collectionClass, $result, $attribute, $format, $context, $collectionKeyType, $collectionValueType);
                    } elseif (\is_array($data) && self::hasScalarElements($collectionValueBaseType, $collectionValueType)) {
                        // elements of a scalar collection are converted and enforced with the very same rules as any other value
                        $result = [];
                        $childContext = null;
                        $valueTypeIdentifier = $collectionValueBaseType->getTypeIdentifier();
                        $valueIsNullable = $collectionValueType->isNullable();
                        // a union that still has another viable member must fail over to it instead of reporting elements,
                        // and nothing is reported when the attribute is skipped
                        $collectElementErrors = isset($context['not_normalizable_value_exceptions']) && !($context[self::SKIP_INVALID_ATTRIBUTES] ?? $this->defaultContext[self::SKIP_INVALID_ATTRIBUTES] ?? false) && 1 === \count(array_filter($types, static fn (Type $t) => !$t->isIdentifiedBy(TypeIdentifier::NULL)));

                        foreach ($data as $key => $value) {
                            if ($collectElementErrors && isset($context['_max_collected_denormalization_errors']) && \count($context['not_normalizable_value_exceptions']) + \count($context['extra_attributes_exceptions'] ?? []) >= $context['_max_collected_denormalization_errors']) {
                                // the errors collected so far are reported without denormalizing the remaining items
                                break;
                            }

                            // values that already have the expected type are the common case, keep them as is
                            if (null === $value ? $valueIsNullable : match ($valueTypeIdentifier) {
                                TypeIdentifier::BOOL => \is_bool($value),
                                TypeIdentifier::FLOAT => \is_float($value),
                                TypeIdentifier::INT => \is_int($value),
                                // a nested collection is an array already, its own elements still have to be checked
                                TypeIdentifier::ARRAY => false,
                                default => \is_string($value),
                            }) {
                                $result[$key] = $value;
                                continue;
                            }

                            $childContext ??= $this->createChildContext($context, $attribute, $format);
                            $childContext['deserialization_path'] = ($context['deserialization_path'] ?? false) ? \sprintf('%s[%s]', $context['deserialization_path'], $key) : "[$key]";

                            try {
                                // the wrapped type is passed on so that a nullable element type keeps accepting null
                                $result[$key] = $this->validateAndDenormalize($collectionValueType, $currentClass, $attribute, $value, $format, $childContext);
                            } catch (NotNormalizableValueException $exception) {
                                if (!$collectElementErrors) {
                                    throw $exception;
                                }

                                // report every offending element, the way nested objects already do
                                $context['not_normalizable_value_exceptions'][] = $exception;
                            }
                        }

                        return $this->buildCollection($collectionClass, $result, $attribute, $format, $context, $collectionKeyType, $collectionValueType);
                    } elseif ($collectionValueBaseType instanceof BuiltinType && TypeIdentifier::ARRAY === $collectionValueBaseType->getTypeIdentifier()) {
                        // get inner type for any nested array
                        $innerType = $collectionValueType;
                        if ($innerType instanceof NullableType) {
                            $innerType = $innerType->getWrappedType();
                        }

                        // note that it will break for any other builtinType
                        $dimensions = '[]';
                        while ($innerType instanceof CollectionType) {
                            $dimensions .= '[]';
                            $innerType = $innerType->getCollectionValueType();
                            if ($innerType instanceof NullableType) {
                                $innerType = $innerType->getWrappedType();
                            }
                        }

                        $innerGenericType = self::findGenericType($innerType);
                        while ($innerType instanceof WrappingTypeInterface) {
                            $innerType = $innerType->getWrappedType();
                        }

                        if ($innerType instanceof ObjectType) {
                            // the builtinType is the inner one and the class is the class followed by []...[]
                            $typeIdentifier = TypeIdentifier::OBJECT;
                            $class = $innerType->getClassName().$dimensions;
                            $context['key_type'] = $collectionKeyType;
                            $context['value_type'] = $collectionValueType;
                            $genericType = $innerGenericType;
                        } else {
                            // default fallback (keep it as array)
                            if ($t instanceof ObjectType) {
                                $typeIdentifier = TypeIdentifier::OBJECT;
                                $class = $t->getClassName();
                            } else {
                                $typeIdentifier = $t->getTypeIdentifier();
                                $class = null;
                            }
                        }
                    } elseif ($t instanceof ObjectType) {
                        $typeIdentifier = TypeIdentifier::OBJECT;
                        $class = $t->getClassName();
                    } else {
                        $typeIdentifier = $t->getTypeIdentifier();
                        $class = null;
                    }
                } else {
                    if ($t instanceof ObjectType) {
                        $typeIdentifier = TypeIdentifier::OBJECT;
                        $class = $t->getClassName();
                    } else {
                        $typeIdentifier = $t->getTypeIdentifier();
                        $class = null;
                    }
                }

                $expectedTypes[TypeIdentifier::OBJECT === $typeIdentifier && $class ? $class : $typeIdentifier->value] = true;

                if ($shapeType || (TypeIdentifier::OBJECT === $typeIdentifier && null !== $class)) {
                    if (!$shapeType && $data instanceof $class) {
                        return $data;
                    }

                    if (!$shapeType && !$this->serializer instanceof DenormalizerInterface) {
                        throw new LogicException(\sprintf('Cannot denormalize attribute "%s" for class "%s" because injected serializer is not a denormalizer.', $attribute, $class));
                    }

                    $childContext = $this->createChildContext($context, $attribute, $format);
                    if ($genericType) {
                        $childContext['generic_type'] = $genericType;
                    }
                    if ($type instanceof UnionType && !\is_array($data) && !\is_object($data)) {
                        // object normalizers leave a scalar to the other types of the union instead of building an empty object from it
                        $childContext['_union_member'] = $type->isNullable();
                    }
                    if ($skip) {
                        ++$work[3];

                        if ($shapeType) {
                            continue;
                        }
                    } elseif ($shapeType || $this->serializer->supportsDenormalization($data, $class, $format, $childContext)) {
                        $errorCounts = $isUnionType ? \array_map(\count(...), array_intersect_key($context, ['not_normalizable_value_exceptions' => true, 'extra_attributes_exceptions' => true])) : [];
                        $value = $shapeType ? $this->denormalizeArrayShape($shapeType, $currentClass, $attribute, $data, $format, $context) : $this->serializer->denormalize($data, $class, $format, $childContext);

                        if ($isUnionType) {
                            // the errors that a type of a union collects make it fail, so that the next types are tried
                            $errors = [];
                            foreach ($errorCounts as $key => $errorCount) {
                                $errors[$key] = array_splice($context[$key], $errorCount);
                            }

                            if ($error = $errors['not_normalizable_value_exceptions'][0] ?? $errors['extra_attributes_exceptions'][0] ?? null) {
                                $failedMember ??= [$value, $errors];

                                throw $error;
                            }
                        }

                        if ($redo) {
                            $work[2] += min($redo, $work[1] - $attempt[1] - $work[2] + $attempt[2]);
                        }

                        return $this->buildCollection($collectionClass, $value, $attribute, $format, $context, $collectionKeyType, $collectionValueType);
                    }
                }

                // JSON only has a Number type corresponding to both int and float PHP types.
                // PHP's json_encode, JavaScript's JSON.stringify, Go's json.Marshal as well as most other JSON encoders convert
                // floating-point numbers like 12.0 to 12 (the decimal part is dropped when possible).
                // PHP's json_decode automatically converts Numbers without a decimal part to integers.
                // To circumvent this behavior, integers are converted to floats when denormalizing JSON based formats and when
                // a float is expected, unless int is accepted as well.
                if (TypeIdentifier::FLOAT === $typeIdentifier && \is_int($data) && !$type->isIdentifiedBy(TypeIdentifier::INT) && null !== $format && str_contains($format, JsonEncoder::FORMAT)) {
                    return (float) $data;
                }

                if (TypeIdentifier::BOOL === $typeIdentifier && (\is_string($data) || \is_int($data)) && ($context[self::FILTER_BOOL] ?? false)) {
                    if (null !== $filtered = filter_var($data, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)) {
                        return $filtered;
                    }

                    $filterBoolFailed = true;
                }

                $dataMatchesExpectedType = match ($typeIdentifier) {
                    TypeIdentifier::ARRAY => \is_array($data),
                    TypeIdentifier::BOOL => \is_bool($data),
                    TypeIdentifier::CALLABLE => \is_callable($data),
                    TypeIdentifier::FALSE => false === $data,
                    TypeIdentifier::FLOAT => \is_float($data),
                    TypeIdentifier::INT => \is_int($data),
                    TypeIdentifier::ITERABLE => is_iterable($data),
                    TypeIdentifier::MIXED => true,
                    TypeIdentifier::NULL => null === $data,
                    TypeIdentifier::OBJECT => \is_object($data) && !$t->isIdentifiedBy(TypeIdentifier::ARRAY),
                    TypeIdentifier::RESOURCE => \is_resource($data),
                    TypeIdentifier::STRING => \is_string($data),
                    TypeIdentifier::TRUE => true === $data,
                    default => false,
                };

                if ($dataMatchesExpectedType) {
                    return $data;
                }
            } catch (UnsupportedException $unsupported) {
                // a type that does not accept the data has no error of its own to report
                if (!$type instanceof UnionType && !isset($context['_union_member'])) {
                    throw $unsupported;
                }
            } catch (NotNormalizableValueException|InvalidArgumentException $e) {
                if (!$type instanceof UnionType) {
                    throw $e;
                }

                $expectedTypes[TypeIdentifier::OBJECT === $typeIdentifier && $class ? $class : $typeIdentifier->value] = true;
            } catch (ExtraAttributesException $e) {
                if (!$type instanceof UnionType) {
                    throw $e;
                }

                $extraAttributesException ??= $e;
            } catch (MissingConstructorArgumentsException $e) {
                if (!$type instanceof UnionType) {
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

        if ($failedMember) {
            // no type accepts the data: report the errors of the first one that collected some
            foreach ($failedMember[1] as $key => $errors) {
                array_push($context[$key], ...$errors);
            }

            return $failedMember[0];
        }

        if ('' === $data && (XmlEncoder::FORMAT === $format || CsvEncoder::FORMAT === $format) && $type->isNullable()) {
            return null;
        }

        if ($extraAttributesException) {
            throw $extraAttributesException;
        }

        if ($missingConstructorArgumentsException) {
            throw $missingConstructorArgumentsException;
        }

        if ($e && !($type instanceof UnionType && !$type instanceof NullableType)) {
            throw $e;
        }

        if (!$enforceTypes) {
            return $data;
        }

        if ($filterBoolFailed && $type->isNullable()) {
            return null;
        }

        throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the "%s" attribute for class "%s" must be one of "%s" ("%s" given).', $attribute, $currentClass, implode('", "', array_keys($expectedTypes)), get_debug_type($data)), $data, array_keys($expectedTypes), $context['deserialization_path'] ?? $attribute);
    }

    /**
     * @internal
     */
    protected function denormalizeParameter(\ReflectionClass $class, \ReflectionParameter $parameter, string $parameterName, mixed $parameterData, array $context, ?string $format = null): mixed
    {
        if ($parameter->isVariadic()) {
            // the type of the property describes the whole list, each item is checked against the type of the parameter below
            $type = null !== $this->propertyTypeExtractor && $parameter->hasType() && class_exists(Type::class) ? Type::mixed() : null;
        } else {
            $type = $this->getType($class->getName(), $parameterName);
        }

        if (null === $type) {
            return parent::denormalizeParameter($class, $parameter, $parameterName, $parameterData, $context, $format);
        }

        if ($templateTypes = $context['template_types'] ?? []) {
            $type = $this->replaceTemplateTypes($type, $templateTypes);
        }

        $parameterType = $parameter->getType();
        static $parameterTypeResolver;
        static $resolvedParameterTypes = [];

        if (null !== $parameterType) {
            $declaringClassName = $parameter->getDeclaringClass()->name ?? $class->name;
            // resolving "self" and "parent" needs only the class names, not the use statements that TypeContextFactory reads from the class file
            $resolvedParameterType = $resolvedParameterTypes[$declaringClassName.'::'.$parameter->getDeclaringFunction()->name][$parameter->name] ??= ($parameterTypeResolver ??= new ReflectionTypeResolver())->resolve($parameterType, new TypeContext($declaringClassName, $declaringClassName));
            if ($resolvedParameterType->isSatisfiedBy(static fn (Type $t) => match (true) {
                $t instanceof BuiltinType && \in_array($t->getTypeIdentifier(), [TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE], true) => !$type->isIdentifiedBy(TypeIdentifier::ARRAY) && !$type->isIdentifiedBy(TypeIdentifier::ITERABLE) && !$type->isSatisfiedBy(static fn (Type $c) => $c instanceof CollectionType),
                $t instanceof BuiltinType && !\in_array($t->getTypeIdentifier(), [TypeIdentifier::NULL, TypeIdentifier::MIXED], true) => !$type->isIdentifiedBy($t->getTypeIdentifier()),
                $t instanceof ObjectType => !$type->isIdentifiedBy($t->getClassName()),
                default => false,
            })) {
                $type = $resolvedParameterType;
            }
        }

        // The constructor builds the collection itself when its parameter accepts a plain array: denormalize the elements into an array instead of building the collection class.
        if (self::acceptsArrayInType($parameter->getType())) {
            $type = self::toArrayOfElements($type);
        }

        $parameterData = $this->validateAndDenormalize($type, $class->getName(), $parameterName, $parameterData, $format, $context);
        $parameterData = $this->applyCallbacks($parameterData, $class->getName(), $parameterName, $format, $context);

        return $this->applyFilterBool($parameter, $parameterData, $context);
    }

    /**
     * Turns a collection class into a plain array of its elements when the attribute is written into a target that accepts an array, so that only targets rejecting arrays get the collection object.
     */
    private function adaptTypeToWriteTarget(Type $type, string $class, string $attribute, array $context): Type
    {
        $arrayType = self::toArrayOfElements($type);

        // the type has no collection class to build, or the target rejects arrays: keep the collection class
        if ($arrayType === $type || !$this->acceptsArrayForAttribute($class, $attribute, $context)) {
            return $type;
        }

        return $arrayType;
    }

    /**
     * Tells whether the attribute is written into a target that accepts a plain array, in which case the declared collection class is not built.
     *
     * A target that cannot be inspected accepts arrays, so that it keeps receiving what it received before collection classes were built.
     *
     * @internal
     */
    protected function acceptsArrayForAttribute(string $class, string $attribute, array $context): bool
    {
        return true;
    }

    /**
     * Tells whether the elements of a collection are scalars, or nested collections of scalars.
     */
    private static function hasScalarElements(Type $collectionValueBaseType, Type $collectionValueType): bool
    {
        if ($collectionValueBaseType instanceof BuiltinType && TypeIdentifier::ARRAY === $collectionValueBaseType->getTypeIdentifier()) {
            while ($collectionValueType instanceof NullableType || $collectionValueType instanceof CollectionType) {
                $collectionValueType = $collectionValueType instanceof NullableType ? $collectionValueType->getWrappedType() : $collectionValueType->getCollectionValueType();
            }

            $collectionValueBaseType = $collectionValueType;
        }

        return $collectionValueBaseType instanceof BuiltinType && \in_array($collectionValueBaseType->getTypeIdentifier(), [TypeIdentifier::BOOL, TypeIdentifier::FLOAT, TypeIdentifier::INT, TypeIdentifier::STRING], true);
    }

    /**
     * Tells whether a collection class can be built from an array of elements.
     */
    private static function acceptsArrayInConstructor(string $class): bool
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();

        // without a constructor taking the elements, the collection cannot be built from the array
        if (null === $constructor || 0 === $constructor->getNumberOfParameters()) {
            return false;
        }

        if (!self::acceptsArrayInType($constructor->getParameters()[0]->getType())) {
            return false;
        }

        foreach (\array_slice($constructor->getParameters(), 1) as $parameter) {
            if (!$parameter->isOptional() && !$parameter->isVariadic()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the type of a plain array of the elements when the type is a collection class of known elements that has array keys, keeping it nullable and union members.
     */
    private static function toArrayOfElements(Type $type): Type
    {
        // building a type is costly and the types of attributes are cached, so are the array types built from them
        static $arrayTypes = new \WeakMap();

        return ($arrayTypes[$type] ??= self::createArrayOfElements($type) ?? false) ?: $type;
    }

    private static function createArrayOfElements(Type $type): ?Type
    {
        if ($type instanceof NullableType) {
            $arrayType = self::createArrayOfElements($type->getWrappedType());

            return null !== $arrayType ? Type::nullable($arrayType) : null;
        }

        if ($type instanceof UnionType) {
            // a member without a collection class, e.g. "User[]", is already an array of elements and is kept as is
            $changed = false;
            $arrayTypes = [];

            foreach ($type->getTypes() as $memberType) {
                if (null !== $arrayType = self::createArrayOfElements($memberType)) {
                    $changed = true;
                } else {
                    $arrayType = $memberType;
                }

                $arrayTypes[(string) $arrayType] = $arrayType;
            }

            if (!$changed) {
                return null;
            }

            return 1 === \count($arrayTypes) ? array_values($arrayTypes)[0] : Type::union(...array_values($arrayTypes));
        }

        if (!$type instanceof CollectionType || null === self::getCollectionContainerClass($type) || $type->getCollectionValueType()->isIdentifiedBy(TypeIdentifier::MIXED)) {
            return null;
        }

        try {
            return Type::array($type->getCollectionValueType(), $type->getCollectionKeyType(), $type->isList());
        } catch (TypeInfoInvalidArgumentException) {
            // object keys, as in SplObjectStorage or WeakMap, cannot be the keys of an array
            return null;
        }
    }

    /**
     * Returns the class of the container of a collection type, when it is an object (e.g. "ArrayCollection" for "ArrayCollection<int, User>").
     */
    private static function getCollectionContainerClass(CollectionType $type): ?string
    {
        $containerType = $type->getWrappedType();

        while ($containerType instanceof WrappingTypeInterface) {
            $containerType = $containerType->getWrappedType();
        }

        return $containerType instanceof ObjectType ? $containerType->getClassName() : null;
    }

    /**
     * Tells whether a parameter type accepts a plain array or iterable of elements.
     *
     * An untyped parameter accepts anything, including an array.
     */
    private static function acceptsArrayInType(?\ReflectionType $type): bool
    {
        if (null === $type) {
            return true;
        }

        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $t) {
            if ($t instanceof \ReflectionNamedType && $t->isBuiltin() && \in_array($t->getName(), ['array', 'iterable', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds the declared collection class from its denormalized elements.
     *
     * A class whose constructor takes the elements is instantiated with them, an interface is delegated to the denormalizer that supports it, and the elements are returned as an array otherwise.
     * Without a collection class, or when a delegate already built the collection, the value is returned as is.
     */
    private function buildCollection(?string $class, mixed $elements, string $attribute, ?string $format, array $context, ?Type $keyType, ?Type $valueType): mixed
    {
        if (null === $class || !\is_array($elements)) {
            return $elements;
        }

        static $buildableFromArray = [];

        if ($buildableFromArray[$class] ??= class_exists($class) && is_a($class, \Traversable::class, true) && (new \ReflectionClass($class))->isInstantiable() && self::acceptsArrayInConstructor($class)) {
            return new $class($elements);
        }

        if (!interface_exists($class) || !$this->serializer instanceof DenormalizerInterface) {
            return $elements;
        }

        $context = $this->createChildContext($context, $attribute, $format);
        // the elements are new ones, as for an array: the collection being populated is left to the write target, which diffs it with adders and removers
        unset($context[self::OBJECT_TO_POPULATE]);
        $context['key_type'] = $keyType;
        $context['value_type'] = $valueType;

        return $this->serializer->supportsDenormalization($elements, $class, $format, $context) ? $this->serializer->denormalize($elements, $class, $format, $context) : $elements;
    }

    /**
     * Returns the generic type that declares the variable types of the given type, if any.
     *
     * Collections are skipped: their variable types describe keys and values, not templates.
     */
    private static function findGenericType(Type $type): ?GenericType
    {
        while ($type instanceof WrappingTypeInterface) {
            if ($type instanceof CollectionType) {
                return null;
            }

            if ($type instanceof GenericType) {
                return $type->getWrappedType() instanceof ObjectType ? $type : null;
            }

            $type = $type->getWrappedType();
        }

        return null;
    }

    /**
     * Pairs the variable types of a generic type with the templates of the mapped class.
     *
     * The variable types are given for the templates of the generic class. A mapped child class can give them other names in its "@extends" and "@implements" tags.
     *
     * Templates that have no variable type are left as is, so that they fall back to their bound.
     *
     * @return array<string, Type>
     */
    private function getTemplateTypes(string $mappedClass, mixed $genericType): array
    {
        if (!$genericType instanceof GenericType
            || !($variableTypes = $genericType->getVariableTypes())
            || !($genericClass = $genericType->getWrappedType()) instanceof ObjectType
            || !is_a($mappedClass, $genericClass->getClassName(), true)
            || !class_exists(PhpDocParser::class)
        ) {
            return [];
        }

        $this->typeContextFactory ??= new TypeContextFactory(new StringTypeResolver());
        $inheritedTemplateTypes = $this->typeContextFactory->createFromClassName($mappedClass, $genericClass->getClassName())->inheritedTemplateTypes;
        $templateTypes = [];

        foreach (array_keys($this->typeContextFactory->createFromClassName($genericClass->getClassName())->templates) as $i => $template) {
            $mappedTemplate = $inheritedTemplateTypes[$template] ?? Type::template($template);

            if (isset($variableTypes[$i]) && $mappedTemplate instanceof TemplateType) {
                $templateTypes[$mappedTemplate->getName()] ??= $variableTypes[$i];
            }
        }

        return $templateTypes;
    }

    /**
     * @param array<string, Type> $templateTypes
     */
    private function replaceTemplateTypes(Type $type, array $templateTypes): Type
    {
        return $type->map(static fn (Type $t): Type => $t instanceof TemplateType ? ($templateTypes[$t->getName()] ?? $t) : $t);
    }

    private function getType(string $currentClass, string $attribute): ?Type
    {
        if (null === $this->propertyTypeExtractor) {
            return null;
        }

        $key = $currentClass.'::'.$attribute;
        if (isset($this->typeCache[$key])) {
            return false === $this->typeCache[$key] ? null : $this->typeCache[$key];
        }

        if (1000 < \count($this->typeCache)) {
            // stop memory leak if there are many keys
            $this->typeCache = \array_slice($this->typeCache, 500, null, true);
            $this->propertyPathTargets = array_intersect_key($this->propertyPathTargets, $this->typeCache);
        }

        // the paths that the class metadata doesn't declare can come from the input
        if ((str_contains($attribute, '.') || str_contains($attribute, '[')) && isset($this->classMetadataFactory?->getMetadataFor($currentClass)->getAttributesMetadata()[$attribute])) {
            $target = false;
            if (null !== $type = $this->getPropertyPathType($currentClass, $attribute, $target)) {
                $this->propertyPathTargets[$key] = $target;

                return $this->typeCache[$key] = $type;
            }

            $this->typeCache[$key] = false;

            return null;
        }

        // asking PropertyInfo about attributes that the class doesn't have would fill its cache with each unknown key
        if (null !== $declared = $this->getDeclaredAttribute($currentClass, $attribute)) {
            [$declaringClass, $name] = $declared;

            if (null !== $type = $this->propertyTypeExtractor->getType($declaringClass, $name)) {
                return $this->typeCache[$key] = $type;
            }
        }

        if ($discriminatorMapping = $this->classDiscriminatorResolver?->getMappingForClass($currentClass)) {
            if ($discriminatorMapping->getTypeProperty() === $attribute) {
                return $this->typeCache[$key] = Type::string();
            }

            foreach ($discriminatorMapping->getTypesMapping() as $mappedClass) {
                if (null !== $declared = $this->getDeclaredAttribute($mappedClass, $attribute)) {
                    [$declaringClass, $name] = $declared;

                    if (null !== $type = $this->propertyTypeExtractor->getType($declaringClass, $name)) {
                        return $this->typeCache[$key] = $type;
                    }
                }
            }
        }

        $this->typeCache[$key] = false;

        return null;
    }

    /**
     * Returns the class and name of the property, getter, setter or constructor argument that the attribute refers to, as PropertyInfo lists it.
     *
     * @return array{string, string}|null
     */
    private function getDeclaredAttribute(string $class, string $attribute): ?array
    {
        if (property_exists($class, $attribute)) {
            return [$class, $attribute];
        }

        if (method_exists($class, '__construct')) {
            foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
                if ($attribute === $parameter->name) {
                    return [$class, $attribute];
                }
            }
        }

        foreach (['get', 'set'] as $prefix) {
            if (method_exists($class, $prefix.$attribute)) {
                // method names are case-insensitive, so the name is read from the method, the way ReflectionExtractor::getProperties() does
                $name = substr((new \ReflectionMethod($class, $prefix.$attribute))->name, 3);

                return [$class, property_exists($class, lcfirst($name)) || (!property_exists($class, $name) && !preg_match('/^[A-Z]{2,}/', $name)) ? lcfirst($name) : $name];
            }
        }

        // PropertyInfo doesn't resolve private properties of parent classes when asked about the child class
        foreach (class_parents($class) ?: [] as $parent) {
            if (property_exists($parent, $attribute)) {
                return [$parent, $attribute];
            }
        }

        return null;
    }

    private function isNullAllowed(string $class, string $attribute): bool
    {
        if (null === $declared = $this->getDeclaredAttribute($class, $attribute)) {
            return false;
        }

        [$class, $name] = $declared;
        // "mixed" doesn't tell more than no type at all, so the PHPDoc decides
        $types = array_filter([
            property_exists($class, $name) ? (new \ReflectionProperty($class, $name))->getType() : null,
            method_exists($class, 'set'.$name) ? ((new \ReflectionMethod($class, 'set'.$name))->getParameters()[0] ?? null)?->getType() : null,
        ], static fn ($type) => $type && 'mixed' !== (string) $type);

        foreach ($types as $type) {
            if (!$type->allowsNull()) {
                return false;
            }
        }

        return (bool) $types;
    }

    /**
     * Sets an attribute and apply the name converter if necessary.
     */
    private function updateData(array &$data, array &$unwrappedKeys, string $attribute, mixed $attributeValue, string $class, ?string $format, array $context, array $attributeContext, ?array $attributesMetadata, array $groups): void
    {
        if (null === $attributeValue && ($attributeContext[self::SKIP_NULL_VALUES] ?? $this->defaultContext[self::SKIP_NULL_VALUES] ?? false)) {
            return;
        }

        if (($metadata = $attributesMetadata[$attribute] ?? null) instanceof AttributeMetadata && null !== $prefix = $metadata->getUnwrappedPrefix()) {
            if (null === $attributeValue) {
                return;
            }

            if ($attributeValue instanceof \ArrayObject) {
                $attributeValue = $attributeValue->getArrayCopy();
            }

            if (!\is_array($attributeValue)) {
                throw new LogicException(\sprintf('Unwrapped property "%s::%s" must normalize to an array.', $class, $attribute));
            }

            foreach ($attributeValue as $key => $value) {
                $key = $prefix.$key;
                if (\array_key_exists($key, $data)) {
                    throw new LogicException(\sprintf('The unwrapped field "%s" is already populated.', $key));
                }

                $data[$key] = $value;
                $unwrappedKeys[$key] = true;
            }

            return;
        }

        // resolve the serialized names and paths with the groups of the top-level context, not the
        // ones a per-attribute #[Context] may override: when denormalizing, the name has to be
        // resolved before the attribute is known, so only the top-level groups can apply there,
        // and the name would not round trip otherwise
        if (null !== $serializedPath = ($attributesMetadata[$attribute] ?? null)?->getSerializedPath($groups)) {
            $propertyAccessor = $this->serializedPathWriter ??= PropertyAccess::createPropertyAccessor();
            if ($propertyAccessor->isReadable($data, $serializedPath) && null !== $propertyAccessor->getValue($data, $serializedPath)) {
                throw new LogicException(\sprintf('The element you are trying to set is already populated: "%s".', (string) $serializedPath));
            }
            $propertyAccessor->setValue($data, $serializedPath, $attributeValue);

            return;
        }

        if ($this->nameConverter) {
            $nameContext = $attributeContext;
            if ($nameContext !== $context) {
                if (\array_key_exists(self::GROUPS, $context)) {
                    $nameContext[self::GROUPS] = $context[self::GROUPS];
                } else {
                    unset($nameContext[self::GROUPS]);
                }
            }
            $attribute = $this->nameConverter->normalize($attribute, $class, $format, $nameContext);
        }

        if (isset($unwrappedKeys[$attribute])) {
            throw new LogicException(\sprintf('The unwrapped field "%s" is already populated.', $attribute));
        }

        $data[$attribute] = $attributeValue;
    }

    /**
     * Is the max depth reached for the given attribute?
     *
     * @param AttributeMetadataInterface[] $attributesMetadata
     */
    private function isMaxDepthReached(array $attributesMetadata, string $class, string $attribute, array &$context): bool
    {
        if (!isset($attributesMetadata[$attribute]) || null === $maxDepth = $attributesMetadata[$attribute]?->getMaxDepth()) {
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

    protected function getAllowedAttributes(string|object $classOrObject, array $context, bool $attributesAsString = false): array|bool
    {
        if (false === $allowedAttributes = parent::getAllowedAttributes($classOrObject, $context, $attributesAsString)) {
            return false;
        }

        foreach (array_keys($this->getDiscriminatorTypes($classOrObject)) as $typeProperty) {
            $allowedAttributes[] = $attributesAsString ? $typeProperty : new AttributeMetadata($typeProperty);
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
     * Returns the type of the last element of a property path, by following the declared types.
     *
     * @param array{string, string}|false $target The class and the name of the property that the path writes, false when the path ends with an index
     */
    private function getPropertyPathType(string $class, string $path, array|false &$target = false): ?Type
    {
        if (!class_exists(PropertyPath::class)) {
            return null;
        }

        try {
            $propertyPath = new PropertyPath($path);
        } catch (InvalidPropertyPathException) {
            return null;
        }

        $type = null;
        $nullSafe = false;
        $target = false;

        foreach ($propertyPath->getElements() as $i => $element) {
            $nullSafe = $nullSafe || $propertyPath->isNullSafe($i);

            while ($type instanceof NullableType || $type instanceof TemplateType) {
                $type = $type->getWrappedType();
            }

            if ($propertyPath->isIndex($i)) {
                if ($type instanceof ArrayShapeType) {
                    if (null === $type = $type->getShape()[$element]['type'] ?? $type->getExtraValueType()) {
                        return null;
                    }
                } elseif ($type instanceof CollectionType) {
                    $type = $type->getCollectionValueType();
                } else {
                    return null;
                }

                $target = false;
                continue;
            }

            if (str_contains($element, '.') || str_contains($element, '[')) {
                return null;
            }

            $templateTypes = [];
            if (null !== $type) {
                if ($type instanceof ObjectShapeType) {
                    if (null === $type = $type->getShape()[$element]['type'] ?? null) {
                        return null;
                    }

                    $target = false;
                    continue;
                }

                $genericType = null;
                if ($type instanceof GenericType) {
                    $genericType = $type;
                    $type = $type->getWrappedType();
                }

                if (!$type instanceof ObjectType) {
                    return null;
                }

                $class = $type->getClassName();
                if (!class_exists($class) && !interface_exists($class, false)) {
                    return null;
                }

                if (null !== $genericType) {
                    $templateTypes = $this->getTemplateTypes($class, $genericType);
                }
            }

            // the classes of a discriminator map can declare the same property with different types
            if (null === $this->getDeclaredAttribute($class, $element) || null === $type = $this->getType($class, $element)) {
                return null;
            }

            if ($templateTypes) {
                $type = $this->replaceTemplateTypes($type, $templateTypes);
            }

            $target = [$class, $element];
        }

        return null !== $type && $nullSafe ? Type::nullable($type) : $type;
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
        unset($context['_union_work']); // changes while the types of a union are tried
        unset($context['not_normalizable_value_exceptions']); // grows with every collected error
        unset($context['extra_attributes_exceptions']); // grows with every collected error
        unset($context['debug_trace_id']); // unique per call when the serializer is traced
        unset($context['deserialization_path']); // differs for each item of a collection
        unset($context['_unwrapped_properties'], $context['_unwrapped_path']);
        // handlers and callbacks don't change which attributes are handled, and closures cannot be serialized
        unset($context[self::CALLBACKS], $context[self::CIRCULAR_REFERENCE_HANDLER], $context[self::MAX_DEPTH_HANDLER]);
        unset($context['_external_discriminator']);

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
    private function getNestedAttributes(string $class, array $context): array
    {
        if (!$this->classMetadataFactory?->hasMetadataFor($class)) {
            return [];
        }

        $properties = [];
        $serializedPaths = [];
        $classMetadata = $this->classMetadataFactory->getMetadataFor($class);
        foreach ($classMetadata->getAttributesMetadata() as $name => $metadata) {
            if (!$serializedPath = $metadata->getSerializedPath($this->getGroups($context))) {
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

    /**
     * A missing index is read as an empty array when it's null-safe, so that "[foo?][bar]" is missing without "foo".
     */
    private function isNestedValueMissing(PropertyPath $path, mixed $data): bool
    {
        foreach ($path->getElements() as $i => $element) {
            if (!\is_array($data)) {
                return false;
            }
            if (!\array_key_exists($element, $data) && !$path->isNullSafe($i)) {
                return true;
            }
            $data = \array_key_exists($element, $data) ? $data[$element] : [];
        }

        return false;
    }

    private function wrapPrefixedFields(array &$data, array &$extraAttributes, string $class, ?array $allowedAttributesMap, ?string $format, array $context): array
    {
        if (!$this->classMetadataFactory?->hasMetadataFor($class)) {
            return [];
        }

        $attributesMetadata = $this->classMetadataFactory->getMetadataFor($class)->getAttributesMetadata();
        $folded = $consumed = $unwrappedProperties = $nestedKeys = [];
        $ownKeys = null;
        foreach ($attributesMetadata as $name => $metadata) {
            if (!$metadata instanceof AttributeMetadata || null === $prefix = $metadata->getUnwrappedPrefix()) {
                continue;
            }

            if ((null !== $allowedAttributesMap && !isset($allowedAttributesMap[$name])) || !$this->isAllowedAttribute($class, $name, $format, $context)) {
                continue;
            }

            $key = $this->nameConverter?->normalize($name, $class, $format, $context) ?? $name;
            $nestedKeys[$key] = $nestedKeys[$name] = true;
            if (null === $ownKeys) {
                $ownKeys = [];
                $groups = $this->getGroups($context);
                foreach ($attributesMetadata as $attribute => $attributeMetadata) {
                    if ((null !== $allowedAttributesMap && !isset($allowedAttributesMap[$attribute])) || !$this->isAllowedAttribute($class, $attribute, $format, $context)) {
                        continue;
                    }

                    if (null === $attributeMetadata->getSerializedPath($groups) && (!$attributeMetadata instanceof AttributeMetadata || null === $attributeMetadata->getUnwrappedPrefix())) {
                        $ownKeys[$this->nameConverter?->normalize($attribute, $class, $format, $context) ?? $attribute] = true;
                    }
                }
            }

            foreach ($data as $inputKey => $value) {
                if (\is_string($inputKey) && str_starts_with($inputKey, $prefix) && $inputKey !== $prefix && !isset($ownKeys[$inputKey])) {
                    $folded[$key][substr($inputKey, \strlen($prefix))] = $value;
                    $consumed[$inputKey] = true;
                    $unwrappedProperties[$name] = [$prefix, $format];
                }
            }
        }

        // A nested key can also be a flat field of another unwrapped property.
        foreach (array_keys($nestedKeys) as $nestedKey) {
            if (\array_key_exists($nestedKey, $data) && !isset($ownKeys[$nestedKey]) && !isset($consumed[$nestedKey])) {
                unset($data[$nestedKey]);

                if (!($context[self::ALLOW_EXTRA_ATTRIBUTES] ?? $this->defaultContext[self::ALLOW_EXTRA_ATTRIBUTES])) {
                    $extraAttributes[] = $nestedKey;
                }
            }
        }

        if ($folded) {
            $data = $folded + array_diff_key($data, $consumed);
        }

        return $unwrappedProperties;
    }

    private function removeNestedValue(array $path, array $data): array
    {
        $element = array_shift($path);
        if (!$path || !($data[$element] ?? null) || !$data[$element] = $this->removeNestedValue($path, $data[$element])) {
            unset($data[$element]);
        }

        return $data;
    }

    private function moveExternalDiscriminator(mixed &$data, array $keys, string $externalKey, array &$externalTypes, array $context): void
    {
        if (!\is_array($data)) {
            return;
        }

        foreach ($keys as $key => $types) {
            if (!\is_string($type = $data[$key] ?? null) || !isset($types[$type])) {
                continue;
            }

            if (isset($externalTypes[$externalKey]) && $externalTypes[$externalKey] !== $type) {
                throw new InvalidArgumentException(\sprintf('The external discriminator "%s" cannot represent both "%s" and "%s".', $externalKey, $externalTypes[$externalKey], $type));
            }

            $externalTypes[$externalKey] = $type;
            unset($data[$key]);
            if (!$data && ($context[self::PRESERVE_EMPTY_OBJECTS] ?? $this->defaultContext[self::PRESERVE_EMPTY_OBJECTS] ?? false)) {
                $data = new \ArrayObject();
            }

            return;
        }
    }

    /**
     * @return array{class-string, ClassDiscriminatorMapping}
     */
    private function getExternalDiscriminatorTypeAndMapping(Type $type, string $attribute): array
    {
        while ($type instanceof WrappingTypeInterface) {
            $type = $type instanceof CollectionType ? $type->getCollectionValueType() : $type->getWrappedType();
        }

        if ($type instanceof ObjectType && null !== $mapping = $this->classDiscriminatorResolver?->getMappingForClass($type->getClassName())) {
            return [$type->getClassName(), $mapping];
        }

        throw new InvalidArgumentException(\sprintf('The "%s" attribute requires a discriminator mapping when using "%s".', $attribute, self::EXTERNAL_DISCRIMINATOR));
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

        $typeProperty = $mapping->getTypeProperty();
        $typeKey = $this->nameConverter?->normalize($typeProperty, $class, $format, $context) ?? $typeProperty;
        $external = $context['_external_discriminator'] ?? null;

        // In 9.0, remove the fallback to the raw type property: denormalize() deprecates that key when the name converter renames it
        $type = ($external['present'] ?? false) ? $external['value'] : ($data[$typeKey] ?? $data[$typeProperty] ?? $mapping->getDefaultType());
        $useExternalPath = null !== $external && ($external['present'] || null === $type);
        if ($useExternalPath) {
            $typeKey = $external['key'];
            $path = $external['path'];
        } else {
            $path = isset($context['deserialization_path']) ? $context['deserialization_path'].'.'.$typeProperty : $typeProperty;
            $typeKey = $typeProperty;
        }

        if (null === $type) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Type property "%s" not found for the abstract object "%s".', $typeKey, $class), null, ['string'], $path, false);
        }

        if (!\is_string($type) && (!\is_object($type) || !method_exists($type, '__toString'))) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type property "%s" for the abstract object "%s" must be a string or a stringable object.', $typeKey, $class), $type, ['string'], $path, false);
        }

        if (null === $mappedClass = $mapping->getClassForType($type)) {
            $message = $useExternalPath
                ? \sprintf('The type "%s" is not a valid value for the external discriminator "%s".', $type, $typeKey)
                : \sprintf('The type "%s" is not a valid value.', $type);
            throw NotNormalizableValueException::createForUnexpectedDataType($message, $type, ['string'], $path, true);
        }

        return $mappedClass;
    }

    /**
     * Returns the types of the discriminator maps the class takes part in, indexed by type property, from the outermost map to the innermost one.
     *
     * @return array<string, string|null>
     */
    private function getDiscriminatorTypes(object|string $classOrObject): array
    {
        if (null === $mapping = $this->classDiscriminatorResolver?->getMappingForMappedObject($classOrObject)) {
            return [];
        }

        $class = \is_object($classOrObject) ? $classOrObject::class : $classOrObject;

        if (!isset($this->discriminatorTypesCache[$class])) {
            $types = [];

            // getMappingForMappedObject() returns the innermost map only, while nested maps read one type property per level
            foreach (class_implements($class) + array_reverse(class_parents($class)) as $mappedClass) {
                if (null !== ($outerMapping = $this->classDiscriminatorResolver->getMappingForClass($mappedClass)) && null !== $type = $outerMapping->getMappedObjectType($class)) {
                    $types[$outerMapping->getTypeProperty()] = $type;
                }
            }

            $this->discriminatorTypesCache[$class] = $types;
        }

        $types = $this->discriminatorTypesCache[$class];
        unset($types[$mapping->getTypeProperty()]);
        $types[$mapping->getTypeProperty()] = $this->classDiscriminatorResolver->getTypeForMappedObject($classOrObject);

        return $types;
    }

    /**
     * Denormalizes the values of an array shape with the types of their keys.
     */
    private function denormalizeArrayShape(ArrayShapeType $type, string $currentClass, string $attribute, array $data, ?string $format, array $context): array
    {
        $shape = $type->getShape();
        $anyValueType = $type->getCollectionValueType();
        $extraKeyType = $type->getExtraKeyType() ?? $type->getCollectionKeyType();
        $extraValueType = $type->getExtraValueType() ?? $anyValueType;
        $collectErrors = isset($context['not_normalizable_value_exceptions']) && !($context[self::SKIP_INVALID_ATTRIBUTES] ?? $this->defaultContext[self::SKIP_INVALID_ATTRIBUTES] ?? false);
        $objectsToPopulate = $context[self::OBJECT_TO_POPULATE] ?? null;
        unset($context[self::OBJECT_TO_POPULATE]);

        if (!\is_array($objectsToPopulate) || array_is_list($objectsToPopulate)) {
            // as in ArrayDenormalizer, positions are not identities
            $objectsToPopulate = [];
        }

        $result = [];

        foreach ($data as $key => $value) {
            if ($collectErrors && isset($context['_max_collected_denormalization_errors']) && \count($context['not_normalizable_value_exceptions']) + \count($context['extra_attributes_exceptions'] ?? []) >= $context['_max_collected_denormalization_errors']) {
                break;
            }

            $valueType = $shape[$key]['type'] ?? $extraValueType;

            // values that already have the expected type are the common case, keep them as is
            if ($valueType instanceof BuiltinType && $valueType->accepts($value)) {
                $result[$key] = $value;
                continue;
            }

            $valueContext = $context;
            $valueContext['deserialization_path'] = ($context['deserialization_path'] ?? false) ? \sprintf('%s[%s]', $context['deserialization_path'], $key) : "[$key]";

            if (\is_object($objectsToPopulate[$key] ?? null) || \is_array($objectsToPopulate[$key] ?? null)) {
                $valueContext[self::OBJECT_TO_POPULATE] = $objectsToPopulate[$key];
            }

            $isScalar = !\is_array($value) && !\is_object($value);
            // scalars are also accepted when they have the type of another key
            if ($tryAnyType = $isScalar && $anyValueType instanceof UnionType) {
                // as in unions, object normalizers must not build an empty object from a scalar
                $valueContext['_union_member'] = $valueType->isNullable();
            }

            try {
                // as for other collections of scalars, a numeric string that PHP turned into an integer is a valid key
                if (!isset($shape[$key]) && !$extraKeyType->accepts($key) && (!$isScalar || $type->isSealed())) {
                    throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('The type of the key "%s" must be "%s" ("%s" given).', $key, $extraKeyType, get_debug_type($key)), $key, [(string) $extraKeyType], $valueContext['deserialization_path'], true);
                }

                try {
                    $result[$key] = $this->validateAndDenormalize($valueType, $currentClass, $attribute, $value, $format, $valueContext);
                } catch (NotNormalizableValueException $exception) {
                    if (!$tryAnyType) {
                        throw $exception;
                    }

                    unset($valueContext['_union_member']);
                    $result[$key] = $this->validateAndDenormalize($anyValueType, $currentClass, $attribute, $value, $format, $valueContext);
                }
            } catch (NotNormalizableValueException $exception) {
                if (!$collectErrors) {
                    throw $exception;
                }

                $context['not_normalizable_value_exceptions'][] = $exception;
            }
        }

        return $result;
    }

    /**
     * Tells whether the type of the collection values is not enough to denormalize the values of an array shape.
     */
    private static function hasTypePerKey(ArrayShapeType $type): bool
    {
        $valueType = $type->getCollectionValueType();
        $isNested = false;
        while ($valueType instanceof CollectionType || $valueType instanceof NullableType) {
            $isNested = $isNested || $valueType instanceof CollectionType;
            $valueType = $valueType instanceof CollectionType ? $valueType->getCollectionValueType() : $valueType->getWrappedType();
        }

        if ($valueType->isIdentifiedBy(TypeIdentifier::MIXED)) {
            return false;
        }

        // nested collections of unions are returned as they are
        return $valueType instanceof UnionType ? !$isNested : !$type->isSealed();
    }

    /**
     * Tells whether the data has all the required keys of an array shape, and no key that it forbids.
     */
    private static function hasKeysOfShape(ArrayShapeType $type, array $data): bool
    {
        foreach ($type->getShape() as $key => $value) {
            if (!($value['optional'] ?? false) && !\array_key_exists($key, $data)) {
                return false;
            }
        }

        return !$type->isSealed() || !array_diff_key($data, $type->getShape());
    }
}
