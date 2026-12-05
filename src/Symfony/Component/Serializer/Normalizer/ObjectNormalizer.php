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

use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;
use Symfony\Component\Serializer\Annotation\Ignore;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorResolverInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;

/**
 * Converts between objects and arrays using the PropertyAccess component.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class ObjectNormalizer extends AbstractObjectNormalizer
{
    private static $reflectionCache = [];

    protected $propertyAccessor;
    protected $propertyInfoExtractor;
    private $writeInfoExtractor;

    private $objectClassResolver;

    public function __construct(?ClassMetadataFactoryInterface $classMetadataFactory = null, ?NameConverterInterface $nameConverter = null, ?PropertyAccessorInterface $propertyAccessor = null, ?PropertyTypeExtractorInterface $propertyTypeExtractor = null, ?ClassDiscriminatorResolverInterface $classDiscriminatorResolver = null, ?callable $objectClassResolver = null, array $defaultContext = [], ?PropertyInfoExtractorInterface $propertyInfoExtractor = null)
    {
        if (!class_exists(PropertyAccess::class)) {
            throw new LogicException('The ObjectNormalizer class requires the "PropertyAccess" component. Install "symfony/property-access" to use it.');
        }

        parent::__construct($classMetadataFactory, $nameConverter, $propertyTypeExtractor, $classDiscriminatorResolver, $objectClassResolver, $defaultContext);

        $this->propertyAccessor = $propertyAccessor ?: PropertyAccess::createPropertyAccessor();

        $this->objectClassResolver = $objectClassResolver ?? function ($class) {
            return \is_object($class) ? \get_class($class) : $class;
        };

        $this->propertyInfoExtractor = $propertyInfoExtractor ?: new ReflectionExtractor();
        $this->writeInfoExtractor = new ReflectionExtractor();
    }

    /**
     * {@inheritdoc}
     */
    public function hasCacheableSupportsMethod(): bool
    {
        return __CLASS__ === static::class;
    }

    /**
     * {@inheritdoc}
     */
    protected function extractAttributes(object $object, ?string $format = null, array $context = [])
    {
        if (\stdClass::class === \get_class($object)) {
            return array_keys((array) $object);
        }

        // If not using groups, detect manually
        $attributes = [];

        // methods
        $class = ($this->objectClassResolver)($object);
        $reflClass = new \ReflectionClass($class);

        foreach ($reflClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $reflMethod) {
            if (
                0 !== $reflMethod->getNumberOfRequiredParameters() ||
                $reflMethod->isStatic() ||
                $reflMethod->isConstructor() ||
                $reflMethod->isDestructor()
            ) {
                continue;
            }

            $name = $reflMethod->name;
            $attributeName = null;

            if (str_starts_with($name, 'get') || str_starts_with($name, 'has')) {
                // getters and hassers
                $attributeName = substr($name, 3);

                if (!$reflClass->hasProperty($attributeName)) {
                    $attributeName = lcfirst($attributeName);
                }
            } elseif (str_starts_with($name, 'is')) {
                // issers
                $attributeName = substr($name, 2);

                if (!$reflClass->hasProperty($attributeName)) {
                    $attributeName = lcfirst($attributeName);
                }
            }

            if (null !== $attributeName && $this->isAllowedAttribute($object, $attributeName, $format, $context)) {
                $attributes[$attributeName] = true;
            }
        }

        // properties
        foreach ($reflClass->getProperties() as $reflProperty) {
            if (!$reflProperty->isPublic()) {
                continue;
            }

            if ($reflProperty->isStatic() || !$this->isAllowedAttribute($object, $reflProperty->name, $format, $context)) {
                continue;
            }

            $attributes[$reflProperty->name] = true;
        }

        return array_keys($attributes);
    }

    /**
     * {@inheritdoc}
     */
    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = [])
    {
        $discriminatorProperty = null;
        if (null !== $this->classDiscriminatorResolver && null !== $mapping = $this->classDiscriminatorResolver->getMappingForMappedObject($object)) {
            $discriminatorProperty = $mapping->getTypeProperty();
        }

        return $attribute === $discriminatorProperty
            ? $this->classDiscriminatorResolver->getTypeForMappedObject($object)
            : $this->propertyAccessor->getValue($object, $attribute);
    }

    /**
     * {@inheritdoc}
     */
    protected function setAttributeValue(object $object, string $attribute, $value, ?string $format = null, array $context = [])
    {
        if ($writeInfo = $this->getWriteInfoInsteadOfGetterSetter($object, $attribute, $value)) {
            if (PropertyWriteInfo::TYPE_PROPERTY === $writeInfo->getType()) {
                $object->{$writeInfo->getName()} = $value;
            }

            return;
        }

        if (is_iterable($value) && $this->isAdderOfExcludedCollection($this->objectClassResolver ? ($this->objectClassResolver)($object) : \get_class($object), $attribute, $format, $context)) {
            return;
        }

        try {
            $this->propertyAccessor->setValue($object, $attribute, $value);
        } catch (NoSuchPropertyException $exception) {
            // Properties not found are ignored
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function getAllowedAttributes($classOrObject, array $context, bool $attributesAsString = false)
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

    protected function isAllowedAttribute($classOrObject, string $attribute, ?string $format = null, array $context = [])
    {
        if (!parent::isAllowedAttribute($classOrObject, $attribute, $format, $context)) {
            return false;
        }
        $class = \is_object($classOrObject) ? \get_class($classOrObject) : $classOrObject;

        if ($context['_read_attributes'] ?? true) {
            return (\is_object($classOrObject) && $this->propertyAccessor->isReadable($classOrObject, $attribute)) || $this->propertyInfoExtractor->isReadable($class, $attribute) || $this->hasAttributeAccessorMethod($class, $attribute);
        }

        if (str_contains($attribute, '.') || str_contains($attribute, '[')) {
            // a property path is writable only when the class metadata declares it as an attribute
            return $this->classMetadataFactory && isset($this->classMetadataFactory->getMetadataFor($class)->getAttributesMetadata()[$attribute]);
        }

        if ($ignoredAttributes = $context[self::IGNORED_ATTRIBUTES] ?? $this->defaultContext[self::IGNORED_ATTRIBUTES]) {
            $foldedAttribute = strtolower(str_replace(['_', ' '], '', $attribute));
            foreach ($ignoredAttributes as $ignoredAttribute) {
                if ($foldedAttribute === strtolower(str_replace(['_', ' '], '', $ignoredAttribute)) && $this->isWrittenByMethod($class, $attribute)) {
                    return false;
                }
            }
        }

        // asking PropertyInfo about attributes that the class doesn't have would fill its cache with each unknown key
        if (null !== ($name = $this->getWritableAttributeName($class, $attribute)) && $this->propertyInfoExtractor->isWritable($class, $name)) {
            return true;
        }

        if (($writeInfo = $this->writeInfoExtractor->getWriteInfo($class, $attribute)) && PropertyWriteInfo::TYPE_NONE !== $writeInfo->getType()) {
            return true;
        }

        return false;
    }

    /**
     * Returns the name of the property or of the setter that the attribute refers to, as PropertyInfo lists it.
     */
    private function getWritableAttributeName(string $class, string $attribute): ?string
    {
        if (property_exists($class, $attribute)) {
            return $attribute;
        }

        if (!method_exists($class, 'set'.$attribute)) {
            return null;
        }

        // method names are case-insensitive, so the name is read from the method, the way ReflectionExtractor::getProperties() does
        $name = substr((new \ReflectionMethod($class, 'set'.$attribute))->name, 3);

        return property_exists($class, lcfirst($name)) || (!property_exists($class, $name) && !preg_match('/^[A-Z]{2,}/', $name)) ? lcfirst($name) : $name;
    }

    private function isWrittenByMethod(string $class, string $attribute): bool
    {
        if (!$writeInfo = $this->writeInfoExtractor->getWriteInfo($class, $attribute, ['enable_constructor_extraction' => false])) {
            return false;
        }

        if (PropertyWriteInfo::TYPE_METHOD === $writeInfo->getType()) {
            return method_exists($class, $writeInfo->getName());
        }

        return PropertyWriteInfo::TYPE_ADDER_AND_REMOVER === $writeInfo->getType();
    }

    /**
     * An adder is shared by the names of its collection, like addRole() for "roles" and "role":
     * it must not write to a collection that is excluded under another of these names.
     */
    private function isAdderOfExcludedCollection(string $class, string $attribute, ?string $format, array $context): bool
    {
        $writeInfo = $this->writeInfoExtractor->getWriteInfo($class, $attribute, ['enable_constructor_extraction' => false]);

        if (!$writeInfo || PropertyWriteInfo::TYPE_ADDER_AND_REMOVER !== $writeInfo->getType()) {
            return false;
        }

        $adder = $writeInfo->getAdderInfo()->getName();
        $isCollectionProperty = strcasecmp($attribute, substr($adder, 3)) && property_exists($class, $attribute);
        $allowedAttributes = $this->getAllowedAttributes($class, $context, true);
        $names = array_merge($this->propertyInfoExtractor->getProperties($class) ?? [], $context[self::IGNORED_ATTRIBUTES] ?? $this->defaultContext[self::IGNORED_ATTRIBUTES]);

        if ($this->classMetadataFactory) {
            $names = array_merge($names, array_keys($this->classMetadataFactory->getMetadataFor($class)->getAttributesMetadata()));
        }

        foreach (array_unique($names) as $name) {
            // the name the adder is made of, like "role" for addRole(), doesn't own the collection
            if ($name === $attribute || !strcasecmp($name, substr($adder, 3))) {
                continue;
            }

            // a name that isn't a property, like "persons" for getPersons(), doesn't own the collection of a property like "people"
            if ($isCollectionProperty && !property_exists($class, $name)) {
                continue;
            }

            if (parent::isAllowedAttribute($class, $name, $format, $context) && (false === $allowedAttributes || \in_array($name, $allowedAttributes, true))) {
                continue;
            }

            $nameWriteInfo = $this->writeInfoExtractor->getWriteInfo($class, $name, ['enable_constructor_extraction' => false]);

            if ($nameWriteInfo && PropertyWriteInfo::TYPE_ADDER_AND_REMOVER === $nameWriteInfo->getType() && !strcasecmp($adder, $nameWriteInfo->getAdderInfo()->getName())) {
                return true;
            }
        }

        return false;
    }

    private function hasAttributeAccessorMethod(string $class, string $attribute): bool
    {
        if (!isset(self::$reflectionCache[$class])) {
            self::$reflectionCache[$class] = new \ReflectionClass($class);
        }

        $reflection = self::$reflectionCache[$class];

        if (!$reflection->hasMethod($attribute)) {
            return false;
        }

        $method = $reflection->getMethod($attribute);

        return !$method->isStatic()
            && (\PHP_VERSION_ID < 80000 || !$method->getAttributes(Ignore::class))
            && !$method->getNumberOfRequiredParameters();
    }

    /**
     * Returns how to write the attribute when PropertyAccessor would call a method named after it, like name($value), that isAllowedAttribute() doesn't account for.
     */
    private function getWriteInfoInsteadOfGetterSetter(object $object, string $attribute, $value): ?PropertyWriteInfo
    {
        $method = str_replace(['_', ' '], '', $attribute);

        if (!method_exists($object, $method) || !(new \ReflectionMethod($object, $method))->getNumberOfParameters()) {
            return null;
        }

        $context = ['enable_constructor_extraction' => false, 'enable_adder_remover_extraction' => is_iterable($value)];
        $writeInfo = $this->writeInfoExtractor->getWriteInfo(\get_class($object), $attribute, ['enable_getter_setter_extraction' => true] + $context);

        if (PropertyWriteInfo::TYPE_METHOD !== $writeInfo->getType()) {
            return null;
        }

        $writeInfoWithoutGetterSetter = $this->writeInfoExtractor->getWriteInfo(\get_class($object), $attribute, $context);

        if (PropertyWriteInfo::TYPE_METHOD === $writeInfoWithoutGetterSetter->getType() && $writeInfo->getName() === $writeInfoWithoutGetterSetter->getName()) {
            return null;
        }

        return $writeInfoWithoutGetterSetter;
    }
}
