<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper;

use Psr\Container\ContainerInterface;
use Symfony\Component\ObjectMapper\Condition\ClassRuleConditionCallableInterface;
use Symfony\Component\ObjectMapper\Exception\LogicException;
use Symfony\Component\ObjectMapper\Exception\MappingException;
use Symfony\Component\ObjectMapper\Exception\MappingTransformException;
use Symfony\Component\ObjectMapper\Exception\NoSuchCallableException;
use Symfony\Component\ObjectMapper\Exception\NoSuchPropertyException;
use Symfony\Component\ObjectMapper\Metadata\ClassMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\EnumMappingMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\Mapping;
use Symfony\Component\ObjectMapper\Metadata\ObjectMapperMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\PropertyMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\PropertyNameCollectionFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\PropertyReadability;
use Symfony\Component\ObjectMapper\Metadata\PropertyTypeMappingMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionClassMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionPropertyMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionPropertyNameCollectionFactory;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException as PropertyAccessorNoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * Object to object mapper.
 *
 * @phpstan-import-type ConstructorParameterMetadata from ClassMetadataFactoryInterface
 * @phpstan-import-type PropertyMetadata from PropertyMetadataFactoryInterface
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class ObjectMapper implements ObjectMapperInterface, ObjectMapperAwareInterface
{
    use ClassHierarchyTrait;

    /**
     * Tracks recursive references.
     */
    private ?\WeakMap $objectMap = null;

    private readonly ObjectMapperMetadataFactoryInterface $metadataFactory;
    private readonly ClassMetadataFactoryInterface $classMetadataFactory;
    private readonly PropertyNameCollectionFactoryInterface $propertyNameCollectionFactory;
    private readonly PropertyMetadataFactoryInterface $propertyMetadataFactory;

    /**
     * @var array<class-string, \ReflectionClass>
     */
    private array $reflectionClasses = [];

    /**
     * Lazy ghosts created by this mapper whose constructor has not run yet.
     */
    private ?\WeakMap $pendingConstruction = null;

    /**
     * @var array<class-string, array<class-string, Mapping[]>>
     */
    private array $classMappingsByTarget = [];

    /**
     * Saves a call to the property metadata factory for each property of each mapped object.
     *
     * @var array<class-string, array<class-string, array<string, PropertyMetadata>>>
     */
    private array $propertyMetadata = [];

    public function __construct(
        ?ObjectMapperMetadataFactoryInterface $metadataFactory = null,
        private readonly ?PropertyAccessorInterface $propertyAccessor = null,
        private readonly ?ContainerInterface $transformCallableLocator = null,
        private readonly ?ContainerInterface $conditionCallableLocator = null,
        private ?ObjectMapperInterface $objectMapper = null,
        ?ClassMetadataFactoryInterface $classMetadataFactory = null,
        ?PropertyNameCollectionFactoryInterface $propertyNameCollectionFactory = null,
        ?PropertyMetadataFactoryInterface $propertyMetadataFactory = null,
    ) {
        $this->metadataFactory = $metadataFactory ??= new PropertyTypeMappingMetadataFactory(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $propertyAccessor));
        $this->classMetadataFactory = $classMetadataFactory ?? new ReflectionClassMetadataFactory($metadataFactory);
        $this->propertyNameCollectionFactory = $propertyNameCollectionFactory ?? new ReflectionPropertyNameCollectionFactory();
        $this->propertyMetadataFactory = $propertyMetadataFactory ?? new ReflectionPropertyMetadataFactory($metadataFactory, $this->classMetadataFactory, $propertyAccessor);
    }

    public function map(object $source, object|string|null $target = null): object
    {
        $constructTarget = false;
        if (\is_object($target) && isset($this->pendingConstruction[$target])) {
            unset($this->pendingConstruction[$target]);
            $constructTarget = true;
        }

        if ($this->objectMap) {
            return $this->doMap($source, $target, $this->objectMap, $constructTarget);
        }

        $this->objectMap = new \WeakMap();
        try {
            return $this->doMap($source, $target, $this->objectMap, $constructTarget);
        } finally {
            $this->objectMap = null;
        }
    }

    private function doMap(object $source, object|string|null $target, \WeakMap $objectMap, bool $constructTarget = false): object
    {
        // the class metadata is keyed by the target too: resolving it from the source alone still needs the metadata factory
        $metadata = null === $target ? $this->metadataFactory->create($source) : null;
        $map = null === $target ? $this->getMapTarget($metadata, null, $source, null, true) : null;
        $target ??= $map?->target;
        $mappingToObject = \is_object($target);

        if (!$target) {
            throw new MappingException(\sprintf('Mapping target not found for source "%s".', get_debug_type($source)));
        }

        if (\is_string($target)) {
            if (!class_exists($target) && !interface_exists($target)) {
                throw new MappingException(\sprintf('Mapping target class "%s" does not exist for source "%s".', $target, get_debug_type($source)));
            }

            $targetRefl = $this->getReflectionClass($target);
            if ($targetRefl->isInterface() || $targetRefl->isAbstract()) {
                $target = $this->resolveConcreteTarget($source, $target);
            }
        }

        // a transform can map an object that is already mapped, or that is being mapped
        if (!$mappingToObject && $objectMap->offsetExists($source) && $objectMap[$source] instanceof $target) {
            return $objectMap[$source];
        }

        $targetRefl = $this->getReflectionClass($target);
        $declaredTarget = $mappedTarget = \is_object($target) ? $target : $targetRefl->newInstanceWithoutConstructor();
        $classMetadata = $this->classMetadataFactory->create($source, $declaredTarget);
        $pairMetadata = &$this->propertyMetadata[$source::class][$declaredTarget::class];

        if (null === $metadata) {
            $metadata = $classMetadata['classMappings'];
            $map = $this->getMapTarget($this->classMappingsByTarget[$source::class][$targetRefl->name] ??= $this->filterMetadataByTarget($metadata, $target), null, $source, null, false);
        }

        if (!$metadata && $classMetadata['classMappingsFromTarget']) {
            $map = $this->getMapTarget($classMetadata['classMappingsFromTarget'], null, $source, null, false);
        }

        if ($map && $map->transform) {
            $targetBeforeTransform = $mappedTarget;
            $valuesBeforeTransform = get_mangled_object_vars($mappedTarget);
            $mappedTarget = $this->applyTransforms($map, $mappedTarget, $source, null);

            if (!\is_object($mappedTarget)) {
                throw new MappingTransformException(\sprintf('Cannot map "%s" to a non-object target of type "%s".', get_debug_type($source), get_debug_type($mappedTarget)));
            }

            if ($mappedTarget === $targetBeforeTransform && $targetRefl->getConstructor()?->isPublic() && get_mangled_object_vars($mappedTarget) === $valuesBeforeTransform) {
                $map = null;
            }
        }

        if (!is_a($mappedTarget, $targetRefl->getName(), false)) {
            throw new MappingException(\sprintf('Expected the mapped object to be an instance of "%s" but got "%s".', $targetRefl->getName(), get_debug_type($mappedTarget)));
        }

        // a child class returned by a transform can have setters that the metadata of the declared target does not know about
        $writeDirectly = !$this->propertyAccessor || $mappedTarget::class === $declaredTarget::class;

        $objectMap[$source] = $mappedTarget;
        $this->initializeLazyObject($source);
        $sourceVars = null;
        $ctorArguments = [];
        $propertyParameters = [];
        $sourceArguments = [];
        $ctorParameterClasses = [];
        $mergedIntoTarget = false;
        if (!$mappingToObject || $constructTarget) {
            foreach ($classMetadata['constructorParameters'] as $parameterName => $parameter) {
                if ($map?->transform && (($parameter['promoted'] ?? false) || ($parameter['propertyOfTheSameType'] ?? false))) {
                    $propertyParameters[] = $parameterName;

                    continue;
                }

                if ($parameter['readOnly'] && $targetRefl->getProperty($parameterName)->isInitialized($mappedTarget)) {
                    continue;
                }

                $ctorParameterClasses[$parameterName] = $parameter['class'] ?? null;
                $propertyMetadata = $pairMetadata[$parameterName] ??= $this->propertyMetadataFactory->create($source, $declaredTarget, $parameterName);
                if ($this->isReadable($source, $parameterName, $propertyMetadata['readability'], $sourceVars)) {
                    $ctorArguments[$parameterName] = $this->getRawValue($source, $parameterName, $propertyMetadata['sourceDeclared'], $propertyMetadata['readability']);
                    $sourceArguments[$parameterName] = $parameter;
                } elseif ($parameter['hasDefault']) {
                    $ctorArguments[$parameterName] = $this->getDefaultValue($targetRefl->getName(), $parameterName, $parameter);
                } else {
                    $ctorArguments[$parameterName] = ($parameter['variadic'] ?? false) ? [] : null;
                }
            }
        }

        // the properties of a virtual proxy are unset, their values are in the proxied instance
        $realSource = $source instanceof LazyObjectInterface ? $source->initializeLazyObject() : $source;
        $realSourceVars = $realSource !== $source ? get_mangled_object_vars($realSource) : [];

        $mapToProperties = [];
        $targetName = $targetRefl->getName();
        $explicitTargets = [];
        $mergeTargets = [];
        $mappedProperties = [];
        $implicitValues = [];
        $rejectedTargets = [];
        foreach ($this->propertyNameCollectionFactory->create($classMetadata['readMetadataFromTarget'] ? $declaredTarget : $source) as $propertyName) {
            $propertyMetadata = $pairMetadata[$propertyName] ??= $this->propertyMetadataFactory->create($source, $declaredTarget, $propertyName);
            $hasSourceMapping = false;
            foreach ($propertyMetadata['mappings'] as $propertyMapping) {
                $mapping = $propertyMapping['mapping'];
                $sourcePropertyName = $propertyMapping['sourceProperty'];
                $targetPropertyName = $propertyMapping['targetProperty'];
                if ($mapping->targetClass) {
                    // like when metadata is read from the target, a target property that has mappings isn't copied by name
                    $mappedProperties[$targetPropertyName] = true;
                } else {
                    $hasSourceMapping = true;
                }

                if (false === $if = $mapping->if) {
                    $rejectedTargets[$targetPropertyName] = true;

                    continue;
                }

                $fn = null;
                $isClassRule = false;
                if ($if && true !== $if) {
                    $fn = $this->getCallable($if, $this->conditionCallableLocator, ConditionCallableInterface::class);
                    $isClassRule = $fn instanceof ClassRuleConditionCallableInterface;
                    if ($isClassRule && !$this->call($fn, null, $source, $mappedTarget)) {
                        $rejectedTargets[$targetPropertyName] = true;

                        continue;
                    }
                }

                if ($propertyMapping['sourceDeclared'] && !$this->isReadable($source, $sourcePropertyName, $propertyMapping['sourceReadability'], $sourceVars)) {
                    continue;
                }

                $value = $this->getRawValue($source, $sourcePropertyName, $propertyMapping['sourceDeclared'], $propertyMapping['sourceReadability']);
                if ($fn && !$isClassRule && !$this->call($fn, $value, $source, $mappedTarget)) {
                    $rejectedTargets[$targetPropertyName] = true;

                    continue;
                }

                $writable = $writeDirectly && $propertyMapping['targetWritable'];
                $sourceValue = $value;
                if (\is_object($value) || $mapping->transform) {
                    $value = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $mapping, $propertyMapping['targetPropertyClass'], $declaredTarget, $targetPropertyName, $ctorArguments, $writable, $ctorParameterClasses[$targetPropertyName] ?? null, $mergeTargets[$targetPropertyName] ?? null);
                }
                // a later mapping of the same property must not write into an object copied as is from the source
                $mergeTargets[$targetPropertyName] = \is_object($value) && $value !== $sourceValue ? $value : null;
                $explicitTargets[$targetPropertyName] = true;
                $this->storeValue($targetPropertyName, $mapToProperties, $ctorArguments, $value, $writable, $propertyMapping['targetSetter'], $targetName);
            }

            // a mapping that a target class declares doesn't rename this property
            if ($hasSourceMapping) {
                $mappedProperties[$propertyName] = true;

                continue;
            }

            if ($propertyMetadata['targetHasProperty']) {
                if (isset($mappedProperties[$propertyName]) || !$this->isReadable($source, $propertyName, $propertyMetadata['readability'], $sourceVars)) {
                    continue;
                }

                if (null !== $propertyMetadata['initializedKey'] && !\array_key_exists($propertyMetadata['initializedKey'], $sourceVars ??= get_mangled_object_vars($source)) && !\array_key_exists($propertyMetadata['initializedKey'], $realSourceVars)) {
                    continue;
                }

                $writable = $writeDirectly && $propertyMetadata['targetWritable'];
                $value = $this->getRawValue($source, $propertyName, $propertyMetadata['sourceDeclared'], $propertyMetadata['readability']);
                if (\is_object($value) || $propertyMetadata['sameNameMapping']?->transform) {
                    $value = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $propertyMetadata['sameNameMapping'], $propertyMetadata['targetPropertyClass'], $declaredTarget, $propertyName, $ctorArguments, $writable, $ctorParameterClasses[$propertyName] ?? null);
                }
                $implicitValues[$propertyName] = [$value, $writable, $propertyMetadata['targetSetter']];

                continue;
            }

            if ($propertyMetadata['mappings'] || !$this->mayHoldNestedSource($source, $this->getPropertyFromHierarchy($this->getReflectionClass($classMetadata['readMetadataFromTarget'] ? $declaredTarget : $source), $propertyName), $targetName)) {
                continue;
            }

            if (!$this->isReadable($source, $propertyName, $propertyMetadata['mergeReadability'], $sourceVars)) {
                continue;
            }

            $rawValue = $this->getRawValue($source, $propertyName, $propertyMetadata['sourceDeclared'], $propertyMetadata['mergeReadability']);
            if (
                \is_object($rawValue)
                // a self-referencing relation maps to the same target by definition, merging it would overwrite the target with the related object's values
                && !$rawValue instanceof $source
                // a lazy ghost created by another property doesn't map the object until it's initialized
                && (!$objectMap->offsetExists($rawValue) || ($mapped = $objectMap[$rawValue]) !== $mappedTarget && (new \ReflectionClass($mapped))->isUninitializedLazyObject($mapped))
                && ($innerMetadata = $this->metadataFactory->create($rawValue))
                && array_any($innerMetadata, static fn (Mapping $m): bool => \is_string($m->target) && is_a($targetName, $m->target, true))
            ) {
                $mergedIntoTarget = true;
                ($this->objectMapper ?? $this)->map($rawValue, $mappedTarget);
            }
        }

        // another mapping can provide the constructor argument of a rejected target, so it's removed only now
        foreach ($rejectedTargets as $propertyName => $_) {
            if (!isset($explicitTargets[$propertyName]) && (isset($mappedProperties[$propertyName]) || !isset($implicitValues[$propertyName]))) {
                unset($ctorArguments[$propertyName]);
            }
        }

        // a target property can be mapped from a source property that comes after the one of the same name
        foreach ($implicitValues as $propertyName => [$value, $writable, $setter]) {
            if (!isset($mappedProperties[$propertyName]) && !isset($explicitTargets[$propertyName])) {
                $this->storeValue($propertyName, $mapToProperties, $ctorArguments, $value, $writable, $setter, $targetName);
            }
        }

        foreach ($sourceArguments as $propertyName => $parameter) {
            if ($map?->transform || !\array_key_exists($propertyName, $ctorArguments) || isset($explicitTargets[$propertyName]) || isset($mappedProperties[$propertyName]) || \array_key_exists($propertyName, $implicitValues)) {
                continue;
            }

            $propertyMetadata = $pairMetadata[$propertyName];
            $value = $ctorArguments[$propertyName];
            if (($parameter['promoted'] ?? false) || ($parameter['propertyOfTheSameType'] ?? false)) {
                if (\is_object($value) || $propertyMetadata['sameNameMapping']?->transform) {
                    $ctorArguments[$propertyName] = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $propertyMetadata['sameNameMapping'], $propertyMetadata['targetPropertyClass'], $declaredTarget, $propertyName, $ctorArguments, $writeDirectly && $propertyMetadata['targetWritable']);
                }
            } elseif (\is_object($value) && $propertyMetadata['targetHasProperty']
                && array_filter([$parameter['class'] ?? null, $propertyMetadata['targetPropertyClass']], static fn (?string $class): bool => null !== $class && !$value instanceof $class)
            ) {
                // only a value that the declared types reject is mapped
                // the transform of the property is left out because it expects a value of the property's type
                $ctorArguments[$propertyName] = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, null, $propertyMetadata['targetPropertyClass'], $declaredTarget, $propertyName, $ctorArguments, $writeDirectly && $propertyMetadata['targetWritable'], $parameter['class'] ?? null);
            }
        }

        foreach ($propertyParameters as $propertyName) {
            $propertyMetadata = $pairMetadata[$propertyName] ??= $this->propertyMetadataFactory->create($source, $declaredTarget, $propertyName);
            if (!isset($explicitTargets[$propertyName]) && !isset($rejectedTargets[$propertyName]) && !isset($mappedProperties[$propertyName]) && !\array_key_exists($propertyName, $implicitValues)
                && ($this->propertyAccessor ? $this->propertyAccessor->isWritable($mappedTarget, $propertyName) : $propertyMetadata['targetWritable'])
                && $this->isReadable($source, $propertyName, $propertyMetadata['readability'], $sourceVars)
            ) {
                $value = $this->getRawValue($source, $propertyName, $propertyMetadata['sourceDeclared'], $propertyMetadata['readability']);
                if (\is_object($value) || $propertyMetadata['sameNameMapping']?->transform) {
                    $value = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $propertyMetadata['sameNameMapping'], $propertyMetadata['targetPropertyClass'], $declaredTarget, $propertyName, $ctorArguments, $writeDirectly && $propertyMetadata['targetWritable']);
                }
                $this->storeValue($propertyName, $mapToProperties, $ctorArguments, $value, $writeDirectly && $propertyMetadata['targetWritable'], $propertyMetadata['targetSetter'], $targetName);
            }
        }

        if ($mappedProperties && $ctorArguments) {
            // like for properties, a property that has mappings isn't copied by name, unless the constructor requires it
            foreach ($classMetadata['constructorParameters'] as $parameterName => $parameter) {
                if (($parameter['hasDefault'] || ($parameter['variadic'] ?? false)) && isset($mappedProperties[$parameterName]) && !isset($explicitTargets[$parameterName])) {
                    unset($ctorArguments[$parameterName]);
                }
            }
        }

        if ($mergedIntoTarget && (!$mappingToObject || $constructTarget) && !$map?->transform && $classMetadata['hasConstructor']) {
            $constructorClass = $targetRefl->getConstructor()->getDeclaringClass();
            foreach ($classMetadata['constructorParameters'] as $parameterName => $parameter) {
                $givenBySource = \array_key_exists($parameterName, $ctorArguments) && (isset($sourceArguments[$parameterName]) || isset($explicitTargets[$parameterName]));
                if (!($parameter['promoted'] ?? false) || $givenBySource) {
                    continue;
                }

                $property = $constructorClass->getProperty($parameterName);
                if (!$property->isPrivate()) {
                    // a child class can redeclare the property with a set hook
                    $property = $targetRefl->getProperty($parameterName);
                }

                if ($property->hasHook(\PropertyHookType::Set) || !$property->isInitialized($mappedTarget)) {
                    continue;
                }

                $value = $property->getRawValue($mappedTarget);

                // an untyped property is null until a value is written to it
                if (null !== $value || $property->hasType()) {
                    $ctorArguments[$parameterName] = $value;
                }
            }
        }

        if ($ctorArguments && !$map?->transform) {
            $ctorArguments = $this->expandVariadicArgument($targetRefl->name, $classMetadata['constructorParameters'], $ctorArguments);
        }

        if ((!$mappingToObject || $constructTarget) && !$map?->transform && $classMetadata['hasConstructor']
            && ($ctorArguments || !$classMetadata['requiredConstructorParameters'])
        ) {
            try {
                $mappedTarget->__construct(...$ctorArguments);
            } catch (\ReflectionException $e) {
                throw new MappingException($e->getMessage(), $e->getCode(), $e);
            }
        }

        foreach ($mapToProperties as $property => [$value, $writable]) {
            if (!$writable) {
                // the metadata of the declared target cannot tell for the child class a transform returned
                $accessorWritable = $mappedTarget::class === $declaredTarget::class ? ($pairMetadata[$property] ??= $this->propertyMetadataFactory->create($source, $declaredTarget, $property))['targetAccessorWritable'] : null;

                if ($accessorWritable ?? $this->propertyAccessor->isWritable($mappedTarget, $property)) {
                    $this->propertyAccessor->setValue($mappedTarget, $property, $value);
                }

                continue;
            }

            // a public(set) readonly property can be written only once
            if (isset($classMetadata['readOnlyProperties'][$property]) && $targetRefl->getProperty($property)->isInitialized($mappedTarget)) {
                continue;
            }

            try {
                $mappedTarget->{$property} = $value;
            } catch (\TypeError $e) {
                if (!$this->propertyAccessor) {
                    throw $e;
                }

                // the accessor converts a DateTime to a DateTimeImmutable and back, or throws its own exception
                $this->propertyAccessor->setValue($mappedTarget, $property, $value);
            }
        }

        return $mappedTarget;
    }

    /**
     * @param PropertyReadability::* $readability
     * @param ?array                 $sourceVars  the properties of the source as get_mangled_object_vars() returns them, computed on first use and shared by the whole map() call
     */
    private function isReadable(object $source, string $propertyName, int $readability, ?array &$sourceVars): bool
    {
        return match ($readability) {
            PropertyReadability::ACCESSOR => $this->propertyAccessor->isReadable($source, $propertyName),
            PropertyReadability::ALWAYS => true,
            PropertyReadability::NEVER => false,
            PropertyReadability::INITIALIZED => \array_key_exists($propertyName, $sourceVars ??= get_mangled_object_vars($source)) || isset($source->{$propertyName}),
            PropertyReadability::DYNAMIC => property_exists($source, $propertyName) || isset($source->{$propertyName}),
        };
    }

    private function mayHoldNestedSource(object $source, ?\ReflectionProperty $property, string $targetName): bool
    {
        if (!$property || $property->hasHooks() || !$property->getDeclaringClass()->isInstance($source)) {
            return true;
        }

        if (!$property->isInitialized($source)) {
            return false;
        }

        $value = $property->getValue($source);

        return \is_object($value) && array_any($this->metadataFactory->create($value), static fn (Mapping $m): bool => \is_string($m->target) && is_a($targetName, $m->target, true));
    }

    /**
     * @param PropertyReadability::* $readability
     */
    private function getRawValue(object $source, string $propertyName, bool $declared, int $readability): mixed
    {
        if (PropertyReadability::ACCESSOR === $readability) {
            try {
                return $this->propertyAccessor->getValue($source, $propertyName);
            } catch (PropertyAccessorNoSuchPropertyException $e) {
                throw new NoSuchPropertyException($e->getMessage(), $e->getCode(), $e);
            }
        }

        if (!$declared && !property_exists($source, $propertyName) && !isset($source->{$propertyName})) {
            throw new NoSuchPropertyException(\sprintf('The property "%s" does not exist on "%s".', $propertyName, get_debug_type($source)));
        }

        return $source->{$propertyName};
    }

    /**
     * @param array<string, mixed> $ctorArguments
     */
    private function getSourceValue(object $source, object $target, mixed $value, \WeakMap $objectMap, ?Mapping $mapping, ?string $targetPropertyClass, object $declaredTarget, string $targetPropertyName, array $ctorArguments, bool $targetWritable, ?string $parameterClass = null, ?object $mergeInto = null): mixed
    {
        if ($mapping?->transform) {
            $value = $this->applyTransforms($mapping, $value, $source, $target);
        }

        if (
            \is_object($value)
            && ($innerMetadata = $this->metadataFactory->create($value, null, $this->getDestinationContext($declaredTarget, $target, $targetPropertyName, $ctorArguments, $targetWritable)))
            && ($innerMetadata = $this->filterMetadataByPropertyType($innerMetadata, $targetPropertyClass, $parameterClass))
            && ($mapTo = $this->getMapTarget($innerMetadata, $value, $source, $target, true))
            && (\is_string($mapTo->target) && class_exists($mapTo->target))
        ) {
            $value = $this->applyTransforms($mapTo, $value, $source, $target);

            // an already mapped source is reusable only when it matches the target resolved for this property
            if ($value === $source && $target instanceof $mapTo->target) {
                $value = $target;
            } elseif ($objectMap->offsetExists($value) && $objectMap[$value] instanceof $mapTo->target) {
                $value = $objectMap[$value];
            } else {
                if ($mapTo->transform) {
                    return $value;
                }

                $refl = $this->getReflectionClass($mapTo->target);
                $mapper = $this->objectMapper ?? $this;

                // readonly properties cannot be written after the constructor ran, so an object with readonly properties is replaced instead
                if ($mergeInto instanceof $mapTo->target && !array_any($this->getAllProperties($this->getReflectionClass($mergeInto)), static fn (\ReflectionProperty $p): bool => $p->isReadOnly())) {
                    // mapping the previous source first lets a reference to the previous source resolve to the merged object
                    $this->initializeLazyObject($mergeInto);

                    return $mapper->map($value, $mergeInto);
                }

                if (!self::canBeLazy($refl)) {
                    return $mapper->map($value, $mapTo->target);
                }

                $ghost = $refl->newLazyGhost(function ($target) use ($mapper, $value, $objectMap) {
                    $previousMap = $this->objectMap;
                    $this->objectMap = $objectMap;
                    try {
                        // the ghost has not run a constructor yet, unlike a caller-supplied target
                        if ($mapper === $this) {
                            $objectMap[$value] = $this->doMap($value, $target, $objectMap, true);
                        } else {
                            // the decorator calls back into map(), which must still construct the ghost
                            $this->pendingConstruction ??= new \WeakMap();
                            $this->pendingConstruction[$target] = true;
                            $objectMap[$value] = $mapper->map($value, $target);
                        }
                    } finally {
                        unset($this->pendingConstruction[$target]);
                        $this->objectMap = $previousMap;
                    }
                });

                // the ghost doesn't replace the target of an object that is already mapped to another class
                if (!$objectMap->offsetExists($value)) {
                    $objectMap[$value] = $ghost;
                }

                return $ghost;
            }
        }

        return $value;
    }

    /**
     * Tells the metadata factory which property the nested value is written into, so that a factory
     * can resolve a mapping from the type of that property.
     *
     * The context is left empty when the mapper cannot write the property: a value that is thrown
     * away must not report a mapping error.
     *
     * @param array<string, mixed> $ctorArguments
     *
     * @return array<string, mixed>
     */
    private function getDestinationContext(object $declaredTarget, object $mappedTarget, string $propertyName, array $ctorArguments, bool $writable): array
    {
        $writable = $writable || \array_key_exists($propertyName, $ctorArguments) || $this->propertyAccessor?->isWritable($mappedTarget, $propertyName);

        return $writable ? ['target' => $declaredTarget::class, 'target_property' => $propertyName] : [];
    }

    /**
     * Store the value either the constructor arguments or as a property to be mapped.
     *
     * A property that cannot be written with an assignment is written by the PropertyAccessor, or dropped right away when there is none.
     * Without a PropertyAccessor, a property that only a setter can write is an error.
     *
     * @param array<string, array{mixed, bool}> $mapToProperties
     * @param array<string, mixed>              $ctorArguments
     */
    private function storeValue(string $propertyName, array &$mapToProperties, array &$ctorArguments, mixed $value, bool $writable, ?string $setter, string $targetClass): void
    {
        if (\array_key_exists($propertyName, $ctorArguments)) {
            $ctorArguments[$propertyName] = $value;

            return;
        }

        if ($writable || $this->propertyAccessor) {
            $mapToProperties[$propertyName] = [$value, $writable];
        } elseif (null !== $setter) {
            throw new LogicException(\sprintf('The "%s::$%s" property can only be written with "%s()", which requires a property accessor. ', $targetClass, $propertyName, $setter).(class_exists(PropertyAccessor::class) ? 'Pass a property accessor to the object mapper, or enable "property_access" in your configuration.' : 'Try running "composer require symfony/property-access".'));
        }
    }

    /**
     * @param-immediately-invoked-callable $fn
     *
     * @param callable(): mixed $fn
     */
    private function call(callable $fn, mixed $value, object $source, ?object $target = null): mixed
    {
        if (\is_string($fn)) {
            return \call_user_func($fn, $value);
        }

        return $fn($value, $source, $target);
    }

    /**
     * @param Mapping[] $metadata
     */
    private function getMapTarget(array $metadata, mixed $value, object $source, ?object $target, bool $enforceUnique = false): ?Mapping
    {
        $mapTo = null;
        foreach ($metadata as $mapAttribute) {
            if (false === $mapAttribute->if) {
                continue;
            }

            if (($if = $mapAttribute->if) && true !== $if && ($fn = $this->getCallable($if, $this->conditionCallableLocator, ConditionCallableInterface::class)) && !$this->call($fn, $value, $source, $target)) {
                continue;
            }

            if ($enforceUnique && null !== $mapTo) {
                throw new MappingException(\sprintf('Ambiguous mapping for "%s". Multiple #[Map] attributes match. Use the "if" parameter to specify conditions.', get_debug_type($value ?? $source)));
            }

            $mapTo = $mapAttribute;
        }

        return $mapTo;
    }

    /**
     * Narrows the class-level mappings of a source to the ones related to the target the caller asked for.
     *
     * A mapping declaring a subclass of that target is kept: its transform can still produce an
     * instance the caller accepts.
     *
     * @param Mapping[] $metadata
     *
     * @return Mapping[]
     */
    private function filterMetadataByTarget(array $metadata, object|string|null $target): array
    {
        if (null === $target) {
            return $metadata;
        }

        $targetClass = \is_object($target) ? $target::class : $target;

        return array_filter($metadata, static fn (Mapping $m): bool => null === $m->target || is_a($targetClass, $m->target, true) || is_a($m->target, $targetClass, true));
    }

    /**
     * Narrows the mappings of a nested object to the one matching the declared types of its destination.
     *
     * The destination is the property the object is mapped into, and the constructor parameter it is passed to, if any.
     * A nested class declaring several #[Map] targets yields one Mapping per target.
     * When the destination is typed, the target that fits every declared type is picked.
     * When none fits, no mapping applies and the value is passed as it is.
     * Mappings carrying a transform are kept: what lands in the destination is the transform's return value, not the declared target.
     *
     * @param Mapping[] $metadata
     *
     * @return Mapping[]
     */
    private function filterMetadataByPropertyType(array $metadata, ?string $propertyClass, ?string $parameterClass = null): array
    {
        if (!$metadata || !$expectedClasses = array_filter([$propertyClass, $parameterClass])) {
            return $metadata;
        }

        $filtered = array_values(array_filter($metadata, static fn (Mapping $m): bool => $m->transform || (\is_string($m->target)
            && class_exists($m->target)
            && array_all($expectedClasses, static fn (string $class): bool => is_a($m->target, $class, true)))
        ));

        return 1 < \count($filtered) ? $metadata : $filtered;
    }

    private function applyTransforms(Mapping $map, mixed $value, object $source, ?object $target): mixed
    {
        if (!$transforms = $map->transform) {
            return $value;
        }

        if (\is_callable($transforms)) {
            $transforms = [$transforms];
        } elseif (!\is_array($transforms)) {
            $transforms = [$transforms];
        }

        foreach ($transforms as $transform) {
            $fn = $this->getCallable($transform, $this->transformCallableLocator, TransformCallableInterface::class);
            if ($fn instanceof ObjectMapperAwareInterface) {
                $fn = $fn->withObjectMapper($this->objectMapper ?? $this);
            }
            $value = $fn instanceof MappingAwareTransformCallableInterface
                ? $fn($value, $source, $target, $map)
                : $this->call($fn, $value, $source, $target);
        }

        return $value;
    }

    /**
     * @param (string|callable(mixed $value, object $object): mixed) $fn
     * @param class-string|null                                      $expectedInterface
     */
    private function getCallable(string|callable $fn, ?ContainerInterface $locator = null, ?string $expectedInterface = null): callable
    {
        if (\is_callable($fn)) {
            if ($expectedInterface && \is_object($fn) && !$fn instanceof \Closure && !$fn instanceof $expectedInterface) {
                throw new NoSuchCallableException(\sprintf('"%s" is not a valid callable. Make sure it implements "%s".', get_debug_type($fn), $expectedInterface));
            }

            return $fn;
        }

        if ($locator?->has($fn)) {
            $callable = $locator->get($fn);

            if ($expectedInterface && !$callable instanceof $expectedInterface) {
                throw new NoSuchCallableException(\sprintf('"%s" is not a valid callable. Make sure it implements "%s".', $fn, $expectedInterface));
            }

            return $callable;
        }

        throw new NoSuchCallableException(\sprintf('"%s" is not a valid callable.', $fn).($expectedInterface ? \sprintf(' If you use a class, make sure it implements "%s".', $expectedInterface) : ''));
    }

    private function getReflectionClass(object|string $objectOrClass): \ReflectionClass
    {
        $class = \is_object($objectOrClass) ? $objectOrClass::class : $objectOrClass;

        try {
            return $this->reflectionClasses[$class] ??= new \ReflectionClass($class);
        } catch (\ReflectionException $e) {
            throw new MappingException($e->getMessage(), $e->getCode(), $e);
        }
    }

    private function initializeLazyObject(object $source): void
    {
        if ($source instanceof LazyObjectInterface) {
            $source->initializeLazyObject();
        } elseif (($refl = $this->getReflectionClass($source))->isUninitializedLazyObject($source)) {
            $refl->initializeLazyObject($source);
        }
    }

    public function withObjectMapper(ObjectMapperInterface $objectMapper): static
    {
        $clone = clone $this;
        $clone->objectMapper = $objectMapper;
        $clone->pendingConstruction = null;

        return $clone;
    }

    /**
     * @param array<string, ConstructorParameterMetadata> $parameters
     */
    private function expandVariadicArgument(string $class, array $parameters, array $arguments): array
    {
        $name = array_key_last($parameters);
        if (!($parameters[$name]['variadic'] ?? false) || !\array_key_exists($name, $arguments)) {
            return $arguments;
        }

        $values = $arguments[$name];
        unset($arguments[$name], $parameters[$name]);

        if (!\is_array($values)) {
            throw new MappingException(\sprintf('The variadic parameter "$%s" of "%s::__construct()" expects an array, "%s" given.', $name, $class, get_debug_type($values)));
        }

        if (!$values) {
            return $arguments;
        }

        $positionalArguments = [];
        foreach ($parameters as $parameterName => $parameter) {
            if (\array_key_exists($parameterName, $arguments)) {
                $positionalArguments[] = $arguments[$parameterName];
            } elseif ($parameter['hasDefault']) {
                $positionalArguments[] = $this->getDefaultValue($class, $parameterName, $parameter);
            } else {
                throw new MappingException(\sprintf('Cannot pass variadic arguments to "%s::__construct()" because the required parameter "$%s" is missing.', $class, $parameterName));
            }
        }

        return array_merge($positionalArguments, $values);
    }

    /**
     * @param ConstructorParameterMetadata $parameter
     */
    private function getDefaultValue(string $class, string $name, array $parameter): mixed
    {
        return ($parameter['defaultCreatesObject'] ?? false) ? (new \ReflectionParameter([$class, '__construct'], $name))->getDefaultValue() : $parameter['default'];
    }

    /**
     * PHP cannot make an object lazy when its class or one of its parents is internal, except stdClass.
     */
    private static function canBeLazy(\ReflectionClass $class): bool
    {
        do {
            if ($class->isInternal() && \stdClass::class !== $class->name) {
                return false;
            }
        } while ($class = $class->getParentClass());

        return true;
    }

    /**
     * Finds the class to instantiate when the caller asks for an abstract class or an interface.
     *
     * @param class-string $target
     *
     * @return class-string
     */
    private function resolveConcreteTarget(object $source, string $target): string
    {
        $candidates = [];
        foreach ($this->metadataFactory->create($source) as $mapping) {
            if (\is_string($mapping->target) && is_a($mapping->target, $target, true) && class_exists($mapping->target)
                && !$this->getReflectionClass($mapping->target)->isAbstract()
                && $this->getMapTarget([$mapping], null, $source, null)
            ) {
                $candidates[$mapping->target] = true;
            }
        }

        $candidates = array_keys($candidates);

        if (1 === \count($candidates)) {
            return $candidates[0];
        }

        if (!$candidates) {
            throw new MappingException(\sprintf('Cannot map "%1$s" to "%2$s": no subclass of "%2$s" maps from it.', get_debug_type($source), $target));
        }

        throw new MappingException(\sprintf('Ambiguous mapping for "%s" to "%s": "%s" match.', get_debug_type($source), $target, implode('", "', $candidates)));
    }
}
