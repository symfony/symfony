<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Metadata;

use Symfony\Component\ObjectMapper\ClassHierarchyTrait;

/**
 * Metadata is cached per source and target class: the decorated factory is expected to derive its mappings from classes, not from instances.
 *
 * @phpstan-import-type ClassMetadata from ClassMetadataFactoryInterface
 *
 * @internal
 *
 * @author Antoine Bluchet <soyuka@gmail.com>
 */
final class ReflectionClassMetadataFactory implements ClassMetadataFactoryInterface
{
    use ClassHierarchyTrait;

    /**
     * @var array<class-string, array<class-string, ClassMetadata>>
     */
    private array $metadata = [];

    public function __construct(
        private readonly ObjectMapperMetadataFactoryInterface $metadataFactory,
    ) {
    }

    public function create(object $source, object $target): array
    {
        return $this->metadata[$source::class][$target::class] ??= $this->doCreate($source, $target);
    }

    /**
     * @return ClassMetadata
     */
    private function doCreate(object $source, object $target): array
    {
        $targetRefl = new \ReflectionClass($target);
        $constructor = $targetRefl->getConstructor();
        $parameters = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $default = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
            $defaultCreatesObject = self::holdsObject($default);
            $parameters[$name] = [
                'hasDefault' => $parameter->isDefaultValueAvailable(),
                // each mapped object needs its own instance of the objects created by a default value
                'default' => $defaultCreatesObject ? null : $default,
                'defaultCreatesObject' => $defaultCreatesObject,
                'readOnly' => $targetRefl->hasProperty($name) && $targetRefl->getProperty($name)->isReadOnly(),
                'variadic' => $parameter->isVariadic(),
                'promoted' => $parameter->isPromoted(),
                'propertyOfTheSameType' => $this->hasPropertyOfTheSameType($targetRefl, $parameter),
                'class' => $this->getDeclaredClass($parameter),
            ];
        }

        $readOnlyProperties = [];
        foreach ($targetRefl->getProperties(\ReflectionProperty::IS_READONLY) as $property) {
            $readOnlyProperties[$property->name] = true;
        }

        $classMappings = $this->filterMetadataByTargetClass($this->metadataFactory->create($source), $target);

        return [
            'readMetadataFromTarget' => !$classMappings && !$this->sourceCarriesPropertyMetadata($source, $target),
            'classMappings' => $classMappings,
            'classMappingsFromTarget' => $classMappings ? [] : $this->filterMetadataBySource($this->filterMetadataByTargetClass($this->metadataFactory->create($target), $target), $source),
            'hasConstructor' => null !== $constructor,
            'constructorParameters' => $parameters,
            'requiredConstructorParameters' => $constructor?->getNumberOfRequiredParameters() ?? 0,
            'readOnlyProperties' => $readOnlyProperties,
        ];
    }

    private static function holdsObject(mixed $value): bool
    {
        return \is_array($value) ? array_any($value, self::holdsObject(...)) : \is_object($value) && !$value instanceof \UnitEnum;
    }

    private function sourceCarriesPropertyMetadata(object $source, object $target): bool
    {
        foreach ($this->getAllProperties(new \ReflectionClass($source)) as $property) {
            if ($this->filterMetadataByTargetClass($this->metadataFactory->create($source, $property->getName()), $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes the mappings that the metadata factory created for another target class.
     *
     * @param Mapping[] $metadata
     *
     * @return list<Mapping>
     */
    private function filterMetadataByTargetClass(array $metadata, object $target): array
    {
        return array_values(array_filter($metadata, static fn (Mapping $m): bool => !$m->targetClass || $target instanceof $m->targetClass));
    }

    /**
     * Narrows the class-level mappings of a target to the ones describing a mapping from the given source.
     *
     * A mapping declaring a source class applies when the given source is an instance of it.
     * A mapping declaring only a target describes the mapping from the target class to that target, so it doesn't apply.
     * A mapping declaring neither applies to any source.
     *
     * @param list<Mapping> $metadata
     *
     * @return list<Mapping>
     */
    private function filterMetadataBySource(array $metadata, object $source): array
    {
        return array_values(array_filter($metadata, static fn (Mapping $m): bool => null !== $m->source ? $source instanceof $m->source : null === $m->target));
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
