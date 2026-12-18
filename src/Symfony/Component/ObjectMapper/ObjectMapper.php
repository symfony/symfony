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
use Symfony\Component\ObjectMapper\Exception\MappingException;
use Symfony\Component\ObjectMapper\Exception\MappingTransformException;
use Symfony\Component\ObjectMapper\Exception\NoSuchCallableException;
use Symfony\Component\ObjectMapper\Exception\NoSuchPropertyException;
use Symfony\Component\ObjectMapper\Metadata\Mapping;
use Symfony\Component\ObjectMapper\Metadata\ObjectMapperMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException as PropertyAccessorNoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * Object to object mapper.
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

    /**
     * Lazy ghosts created by this mapper whose constructor has not run yet.
     */
    private ?\WeakMap $pendingConstruction = null;

    public function __construct(
        private readonly ObjectMapperMetadataFactoryInterface $metadataFactory = new ReflectionObjectMapperMetadataFactory(),
        private readonly ?PropertyAccessorInterface $propertyAccessor = null,
        private readonly ?ContainerInterface $transformCallableLocator = null,
        private readonly ?ContainerInterface $conditionCallableLocator = null,
        private ?ObjectMapperInterface $objectMapper = null,
    ) {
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
        $metadata = $this->filterMetadataByTargetClass($this->metadataFactory->create($source), $target);
        $map = $this->getMapTarget($this->filterMetadataByTarget($metadata, $target), null, $source, null, null === $target);
        $target ??= $map?->target;
        $mappingToObject = \is_object($target);

        if (!$target) {
            throw new MappingException(\sprintf('Mapping target not found for source "%s".', get_debug_type($source)));
        }

        if (\is_string($target) && !class_exists($target)) {
            throw new MappingException(\sprintf('Mapping target class "%s" does not exist for source "%s".', $target, get_debug_type($source)));
        }

        // a transform can map an object that is already mapped, or that is being mapped
        if (!$mappingToObject && $objectMap->offsetExists($source) && $objectMap[$source] instanceof $target) {
            return $objectMap[$source];
        }

        try {
            $targetRefl = new \ReflectionClass($target);
        } catch (\ReflectionException $e) {
            throw new MappingException($e->getMessage(), $e->getCode(), $e);
        }

        $mappedTarget = $mappingToObject ? $target : $targetRefl->newInstanceWithoutConstructor();

        if (!$metadata && $targetMetadata = $this->filterMetadataBySource($this->filterMetadataByTargetClass($this->metadataFactory->create($mappedTarget), $targetRefl->name), $source)) {
            $metadata = $targetMetadata;
            $map = $this->getMapTarget($metadata, null, $source, null, false);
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

        $objectMap[$source] = $mappedTarget;
        $ctorArguments = [];
        $ctorParameters = [];
        $sourceArguments = [];
        $mergedIntoTarget = false;
        $targetConstructor = $targetRefl->getConstructor();
        $propertyParameters = [];
        if (!$mappingToObject || $constructTarget) {
            foreach ($targetConstructor?->getParameters() ?? [] as $parameter) {
                if ($map?->transform && ($parameter->isPromoted() || $this->hasPropertyOfTheSameType($targetRefl, $parameter))) {
                    $propertyParameters[] = $parameter->name;

                    continue;
                }

                $parameterName = $parameter->getName();

                if ($targetRefl->hasProperty($parameterName)) {
                    $property = $targetRefl->getProperty($parameterName);

                    if ($property->isReadOnly() && $property->isInitialized($mappedTarget)) {
                        continue;
                    }
                }

                $ctorParameters[$parameterName] = $parameter;
                if ($this->isReadable($source, $parameterName)) {
                    $ctorArguments[$parameterName] = $this->getRawValue($source, $parameterName);
                    $sourceArguments[$parameterName] = $parameter;
                } elseif ($parameter->isDefaultValueAvailable()) {
                    $ctorArguments[$parameterName] = $parameter->getDefaultValue();
                } else {
                    $ctorArguments[$parameterName] = $parameter->isVariadic() ? [] : null;
                }
            }
        }

        $readMetadataFrom = $source;
        $refl = $this->getSourceReflectionClass($source, $targetRefl->name) ?? $targetRefl;

        // When source contains no metadata, we read metadata on the target instead
        if ($readMetadataFromTarget = $refl === $targetRefl) {
            $readMetadataFrom = $mappedTarget;
        }

        // the properties of a virtual proxy are unset, their values are in the proxied instance
        $realSource = $source instanceof LazyObjectInterface ? $source->initializeLazyObject() : $source;
        $realRefl = $realSource === $source ? $refl : new \ReflectionClass($realSource);

        $mapToProperties = [];
        $targetName = $targetRefl->getName();
        $explicitTargets = [];
        $mappedProperties = [];
        $implicitValues = [];
        $rejectedTargets = [];
        foreach ($this->getAllProperties($refl) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $propertyName = $property->getName();
            $mappings = $this->metadataFactory->create($readMetadataFrom, $propertyName);
            $mappings = array_filter($mappings, static fn (Mapping $m): bool => !$m->targetClass || is_a($targetName, $m->targetClass, true));
            if ($readMetadataFromTarget) {
                $mappings = array_filter($mappings, static fn (Mapping $m): bool => null !== $m->source || ($m->target ?? $propertyName) === $propertyName);
            }
            foreach ($mappings as $mapping) {
                // when metadata is read from the source, $mapping->source describes the reverse mapping and must not be resolved against $source, unless the mapping comes from a target class
                $sourcePropertyName = $readMetadataFromTarget || $mapping->targetClass ? $mapping->source ?? $propertyName : $propertyName;

                $targetPropertyName = $mapping->target ?? $propertyName;
                if ($mapping->targetClass) {
                    // like when metadata is read from the target, a target property that has mappings isn't copied by name
                    $mappedProperties[$targetPropertyName] = true;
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

                if (!$this->isReadable($source, $sourcePropertyName)
                    && $this->getPropertyFromHierarchy(new \ReflectionClass($source), $sourcePropertyName)
                ) {
                    continue;
                }

                $value = $this->getRawValue($source, $sourcePropertyName);
                if ($fn && !$isClassRule && !$this->call($fn, $value, $source, $mappedTarget)) {
                    $rejectedTargets[$targetPropertyName] = true;

                    continue;
                }

                $value = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $mapping, $targetPropertyName, $ctorParameters[$targetPropertyName] ?? null);
                $explicitTargets[$targetPropertyName] = true;
                $this->storeValue($targetPropertyName, $mapToProperties, $ctorArguments, $value);
            }

            // a mapping that a target class declares doesn't rename this property
            if (array_any($mappings, static fn (Mapping $m): bool => !$m->targetClass)) {
                $mappedProperties[$propertyName] = true;

                continue;
            }

            if ($this->getPropertyFromHierarchy($targetRefl, $propertyName)) {
                if (isset($mappedProperties[$propertyName]) || !$this->isReadable($source, $propertyName)) {
                    continue;
                }

                $sourceProperty = $this->getPropertyFromHierarchy($realRefl, $propertyName);
                if ($sourceProperty && $refl->isInstance($source) && !$sourceProperty->isInitialized($realSource)) {
                    continue;
                }

                // when metadata is read from the source, an explicitly inbound #[Map] declared on the
                // target property itself is never surfaced above, so honor its transform here
                $sameNameMapping = $readMetadataFromTarget ? null : $this->getSameNameTargetMapping($mappedTarget, $propertyName);

                $implicitValues[$propertyName] = $this->getSourceValue($source, $mappedTarget, $this->getRawValue($source, $propertyName), $objectMap, $sameNameMapping, $propertyName, $ctorParameters[$propertyName] ?? null);

                continue;
            }

            if ($mappings || !$this->mayHoldNestedSource($source, $property, $targetName)) {
                continue;
            }

            if (!$this->isReadable($source, $propertyName, $refl)) {
                continue;
            }

            $rawValue = $this->getRawValue($source, $propertyName);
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

        // a target property can be mapped from a source property that comes after the one of the same name
        $implicitValues = array_diff_key($implicitValues, $mappedProperties);

        // another mapping can provide the constructor argument of a rejected target, so it's removed only now
        foreach ($rejectedTargets as $propertyName => $_) {
            if (!isset($explicitTargets[$propertyName]) && !\array_key_exists($propertyName, $implicitValues)) {
                unset($ctorArguments[$propertyName]);
            }
        }

        foreach ($implicitValues as $propertyName => $value) {
            if (!isset($explicitTargets[$propertyName])) {
                $this->storeValue($propertyName, $mapToProperties, $ctorArguments, $value);
            }
        }

        foreach ($sourceArguments as $propertyName => $parameter) {
            if ($map?->transform || !\array_key_exists($propertyName, $ctorArguments) || isset($explicitTargets[$propertyName]) || isset($mappedProperties[$propertyName]) || \array_key_exists($propertyName, $implicitValues)) {
                continue;
            }

            $value = $ctorArguments[$propertyName];
            if ($parameter->isPromoted() || $this->hasPropertyOfTheSameType($targetRefl, $parameter)) {
                $ctorArguments[$propertyName] = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, $readMetadataFromTarget ? null : $this->getSameNameTargetMapping($mappedTarget, $propertyName), $propertyName);
            } elseif (($targetProperty = $this->getPropertyFromHierarchy($targetRefl, $propertyName))
                && array_filter([$this->getDeclaredClass($parameter), $this->getDeclaredClass($targetProperty)], static fn (?string $class): bool => null !== $class && !$value instanceof $class)
            ) {
                // only a value that the declared types reject is mapped
                // the transform of the property is left out because it expects a value of the property's type
                $ctorArguments[$propertyName] = $this->getSourceValue($source, $mappedTarget, $value, $objectMap, null, $propertyName, $parameter);
            }
        }

        foreach ($propertyParameters as $propertyName) {
            if (!isset($explicitTargets[$propertyName]) && !isset($rejectedTargets[$propertyName]) && !isset($mappedProperties[$propertyName]) && !\array_key_exists($propertyName, $implicitValues)
                && ($this->propertyAccessor ? $this->propertyAccessor->isWritable($mappedTarget, $propertyName) : $this->propertyIsMappable($targetRefl, $mappedTarget, $propertyName))
                && $this->isReadable($source, $propertyName)
            ) {
                $value = $this->getSourceValue($source, $mappedTarget, $this->getRawValue($source, $propertyName), $objectMap, $readMetadataFromTarget ? null : $this->getSameNameTargetMapping($mappedTarget, $propertyName), $propertyName);
                $this->storeValue($propertyName, $mapToProperties, $ctorArguments, $value);
            }
        }

        if ($mappedProperties && $ctorArguments) {
            // like for properties, a property that has mappings isn't copied by name, unless the constructor requires it
            foreach ($targetConstructor->getParameters() as $parameter) {
                if ($parameter->isOptional() && isset($mappedProperties[$parameter->name]) && !isset($explicitTargets[$parameter->name])) {
                    unset($ctorArguments[$parameter->name]);
                }
            }
        }

        if ($mergedIntoTarget && (!$mappingToObject || $constructTarget) && !$map?->transform && $targetConstructor) {
            foreach ($targetConstructor->getParameters() as $parameter) {
                $parameterName = $parameter->name;
                $givenBySource = \array_key_exists($parameterName, $ctorArguments) && (isset($sourceArguments[$parameterName]) || isset($explicitTargets[$parameterName]));
                if (!$parameter->isPromoted() || $givenBySource) {
                    continue;
                }

                $property = $targetConstructor->getDeclaringClass()->getProperty($parameterName);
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

        if ($ctorArguments && !$map?->transform && $targetConstructor?->isVariadic()) {
            $ctorArguments = $this->expandVariadicArgument($targetConstructor, $ctorArguments);
        }

        if ((!$mappingToObject || $constructTarget) && !$map?->transform && $targetConstructor
            && ($ctorArguments || !$targetConstructor->getNumberOfRequiredParameters())
        ) {
            try {
                $mappedTarget->__construct(...$ctorArguments);
            } catch (\ReflectionException $e) {
                throw new MappingException($e->getMessage(), $e->getCode(), $e);
            }
        }

        foreach ($mapToProperties as $property => $value) {
            if ($this->propertyAccessor) {
                if ($this->propertyAccessor->isWritable($mappedTarget, $property)) {
                    $this->propertyAccessor->setValue($mappedTarget, $property, $value);
                }

                continue;
            }

            if (!$this->propertyIsMappable($targetRefl, $mappedTarget, $property)) {
                continue;
            }

            $mappedTarget->{$property} = $value;
        }

        return $mappedTarget;
    }

    private function isReadable(object $source, string $propertyName, ?\ReflectionClass $refl = null): bool
    {
        if ($this->propertyAccessor) {
            return $this->propertyAccessor->isReadable($source, $propertyName);
        }

        if (!property_exists($source, $propertyName)) {
            // only a private property declared by a parent class is invisible to property_exists();
            // like any other non-public property, it can only be read through magic __get()
            if ($this->getPropertyFromHierarchy($refl ??= new \ReflectionClass($source), $propertyName)) {
                return method_exists($source, '__get');
            }

            return isset($source->{$propertyName});
        }

        $refl ??= new \ReflectionClass($source);

        if (!$refl->hasProperty($propertyName)) {
            // ReflectionClass doesn't see dynamic properties: property_exists() matched one, and those are always public
            return true;
        }

        $property = $refl->getProperty($propertyName);

        if (!$property->isPublic() || $property->isStatic()) {
            // a non-public or static property can only be read through magic __get()
            return method_exists($source, '__get');
        }

        if ($property->isVirtual()) {
            return $property->hasHook(\PropertyHookType::Get);
        }

        // an uninitialized property is not readable, unless unset() re-enabled magic methods on it
        return $property->isInitialized($source) || isset($source->{$propertyName});
    }

    private function mayHoldNestedSource(object $source, \ReflectionProperty $property, string $targetName): bool
    {
        if ($property->hasHooks() || !$property->getDeclaringClass()->isInstance($source)) {
            return true;
        }

        if (!$property->isInitialized($source)) {
            return false;
        }

        $value = $property->getValue($source);

        return \is_object($value) && array_any($this->metadataFactory->create($value), static fn (Mapping $m): bool => \is_string($m->target) && is_a($targetName, $m->target, true));
    }

    private function getRawValue(object $source, string $propertyName): mixed
    {
        if ($this->propertyAccessor) {
            try {
                return $this->propertyAccessor->getValue($source, $propertyName);
            } catch (PropertyAccessorNoSuchPropertyException $e) {
                throw new NoSuchPropertyException($e->getMessage(), $e->getCode(), $e);
            }
        }

        if (!property_exists($source, $propertyName) && !isset($source->{$propertyName})
            && !$this->getPropertyFromHierarchy(new \ReflectionClass($source), $propertyName)
        ) {
            throw new NoSuchPropertyException(\sprintf('The property "%s" does not exist on "%s".', $propertyName, get_debug_type($source)));
        }

        return $source->{$propertyName};
    }

    /**
     * Returns the unconditional #[Map] declared on the target's own property when it explicitly
     * describes an inbound same-name copy, so its transform still applies even when the iteration
     * reads metadata from the source side. A mapping that omits "source" describes how the property
     * is read when its own class is the source, and must not be applied in this direction.
     * Conditional mappings are left to the regular same-name copy, which does not evaluate
     * conditions. Mappings carrying a target class are synthesized for another target and must not
     * leak their transform into this one.
     */
    private function getSameNameTargetMapping(object $target, string $propertyName): ?Mapping
    {
        foreach ($this->metadataFactory->create($target, $propertyName) as $mapping) {
            if (null === $mapping->if
                && !$mapping->targetClass
                && $propertyName === $mapping->source
                && ($mapping->target ?? $propertyName) === $propertyName
            ) {
                return $mapping;
            }
        }

        return null;
    }

    private function getSourceValue(object $source, object $target, mixed $value, \WeakMap $objectMap, ?Mapping $mapping = null, ?string $targetPropertyName = null, ?\ReflectionParameter $parameter = null): mixed
    {
        if ($mapping?->transform) {
            $value = $this->applyTransforms($mapping, $value, $source, $target);
        }

        if (
            \is_object($value)
            && ($innerMetadata = $this->metadataFactory->create($value))
            && ($innerMetadata = $this->filterMetadataByPropertyType($innerMetadata, $target, $targetPropertyName, $parameter))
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

                $refl = new \ReflectionClass($mapTo->target);
                $mapper = $this->objectMapper ?? $this;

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
     * Store the value either the constructor arguments or as a property to be mapped.
     *
     * @param array<string, mixed> $mapToProperties
     * @param array<string, mixed> $ctorArguments
     */
    private function storeValue(string $propertyName, array &$mapToProperties, array &$ctorArguments, mixed $value): void
    {
        if (\array_key_exists($propertyName, $ctorArguments)) {
            $ctorArguments[$propertyName] = $value;

            return;
        }

        $mapToProperties[$propertyName] = $value;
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
     * Narrows the class-level mappings of a target to the ones describing a mapping from the given source.
     *
     * A mapping declaring a source class applies when the given source is an instance of it.
     * A mapping declaring only a target describes the mapping from the target class to that target, so it doesn't apply.
     * A mapping declaring neither applies to any source.
     *
     * @param Mapping[] $metadata
     *
     * @return Mapping[]
     */
    private function filterMetadataBySource(array $metadata, object $source): array
    {
        return array_filter($metadata, static fn (Mapping $m): bool => null !== $m->source ? is_a($source, $m->source) : null === $m->target);
    }

    /**
     * Removes the mappings that the metadata factory created for another target class.
     *
     * @param Mapping[] $metadata
     *
     * @return Mapping[]
     */
    private function filterMetadataByTargetClass(array $metadata, object|string|null $target): array
    {
        if (null === $target) {
            return $metadata;
        }

        return array_filter($metadata, static fn (Mapping $m): bool => !$m->targetClass || is_a($target, $m->targetClass, true));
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
    private function filterMetadataByPropertyType(array $metadata, object $target, ?string $targetPropertyName, ?\ReflectionParameter $parameter = null): array
    {
        if (null === $targetPropertyName || !$metadata) {
            return $metadata;
        }

        $property = $this->getPropertyFromHierarchy(new \ReflectionClass($target), $targetPropertyName);
        if (!$expectedClasses = array_filter([$property ? $this->getDeclaredClass($property) : null, $parameter ? $this->getDeclaredClass($parameter) : null])) {
            return $metadata;
        }

        $filtered = array_values(array_filter($metadata, static function (Mapping $m) use ($expectedClasses): bool {
            if ($m->transform) {
                return true;
            }

            if (!\is_string($m->target) || !class_exists($m->target)) {
                return false;
            }

            foreach ($expectedClasses as $class) {
                if (!is_a($m->target, $class, true)) {
                    return false;
                }
            }

            return true;
        }));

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
            $value = $this->call($fn, $value, $source, $target);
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

    /**
     * @return ?\ReflectionClass<object|T>
     */
    private function getSourceReflectionClass(object $source, string $target): ?\ReflectionClass
    {
        $metadata = $this->filterMetadataByTargetClass($this->metadataFactory->create($source), $target);
        try {
            $refl = new \ReflectionClass($source);
        } catch (\ReflectionException $e) {
            throw new MappingException($e->getMessage(), $e->getCode(), $e);
        }

        if ($source instanceof LazyObjectInterface) {
            $source->initializeLazyObject();
        } elseif ($refl->isUninitializedLazyObject($source)) {
            $refl->initializeLazyObject($source);
        }

        if ($metadata) {
            return $refl;
        }

        foreach ($this->getAllProperties($refl) as $property) {
            if ($this->filterMetadataByTargetClass($this->metadataFactory->create($source, $property->getName()), $target)) {
                return $refl;
            }
        }

        return null;
    }

    private function propertyIsMappable(\ReflectionClass $targetRefl, object $target, int|string $property): bool
    {
        if (!$targetRefl->hasProperty($property) || !($reflProperty = $targetRefl->getProperty($property))->isPublic() || $reflProperty->isStatic()) {
            return false;
        }

        // readonly properties are also protected(set), unless declared public(set)
        if ($reflProperty->isPrivateSet() || $reflProperty->isProtectedSet()) {
            return false;
        }

        if ($reflProperty->isVirtual()) {
            return $reflProperty->hasHook(\PropertyHookType::Set);
        }

        return !$reflProperty->isReadOnly() || !$reflProperty->isInitialized($target);
    }

    public function withObjectMapper(ObjectMapperInterface $objectMapper): static
    {
        $clone = clone $this;
        $clone->objectMapper = $objectMapper;
        $clone->pendingConstruction = null;

        return $clone;
    }

    private function expandVariadicArgument(\ReflectionMethod $constructor, array $arguments): array
    {
        $parameters = $constructor->getParameters();
        $name = array_pop($parameters)->name;
        if (!\array_key_exists($name, $arguments)) {
            return $arguments;
        }

        $values = $arguments[$name];
        unset($arguments[$name]);

        if (!\is_array($values)) {
            throw new MappingException(\sprintf('The variadic parameter "$%s" of "%s::__construct()" expects an array, "%s" given.', $name, $constructor->class, get_debug_type($values)));
        }

        if (!$values) {
            return $arguments;
        }

        $positionalArguments = [];
        foreach ($parameters as $parameter) {
            if (\array_key_exists($parameter->name, $arguments)) {
                $positionalArguments[] = $arguments[$parameter->name];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $positionalArguments[] = $parameter->getDefaultValue();
            } else {
                throw new MappingException(\sprintf('Cannot pass variadic arguments to "%s::__construct()" because the required parameter "$%s" is missing.', $constructor->class, $parameter->name));
            }
        }

        return array_merge($positionalArguments, $values);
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
     * Returns whether the target declares a property with the name and type of the parameter, or the nullable version of that type.
     */
    private function hasPropertyOfTheSameType(\ReflectionClass $targetRefl, \ReflectionParameter $parameter): bool
    {
        if (!$parameter->hasType() || !$property = $this->getPropertyFromHierarchy($targetRefl, $parameter->name)) {
            return false;
        }

        $parameterType = $parameter->getType();
        $propertyType = $property->getType();

        if ($parameterType instanceof \ReflectionNamedType && $propertyType instanceof \ReflectionNamedType) {
            return $parameterType->getName() === $propertyType->getName() && (!$parameterType->allowsNull() || $propertyType->allowsNull());
        }

        return (string) $parameterType === (string) $propertyType;
    }
}
