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

use Doctrine\Persistence\Proxy;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\ClassHierarchyTrait;

/**
 * Maps classes based on attributes found on the target class and its properties.
 *
 * @author Florent Blaison <florent.blaison@gmail.com>
 */
final class ReverseClassObjectMapperMetadataFactory implements ObjectMapperMetadataFactoryInterface
{
    use ClassHierarchyTrait;

    /**
     * @var array<string, list<Mapping>>
     */
    private array $attributesCache = [];

    /**
     * @var array<class-string, bool>
     */
    private array $declaresMappings = [];

    /**
     * @param array<class-string, class-string|list<class-string>> $classMap Targets for a given source must be unique
     */
    public function __construct(
        private readonly ObjectMapperMetadataFactoryInterface $objectMapperMetadataFactory,
        private readonly array $classMap,
    ) {
    }

    public function create(object $object, ?string $property = null, array $context = []): array
    {
        $class = $object::class;
        $key = $class.($property ? '.'.$property : '');

        if (isset($this->attributesCache[$key])) {
            return $this->attributesCache[$key];
        }

        $mappings = $this->objectMapperMetadataFactory->create($object, $property, $context);
        $mappedClass = $object instanceof Proxy && !isset($this->classMap[$class]) ? get_parent_class($object) : $class;
        $targetClasses = (array) ($this->classMap[$mappedClass] ?? []);

        if (!$targetClasses) {
            return $mappings;
        }

        if (!$property) {
            foreach ($targetClasses as $targetClass) {
                if (array_any($mappings, static fn (Mapping $m): bool => $m->target === $targetClass)) {
                    continue;
                }

                $matched = false;
                foreach ((new \ReflectionClass($targetClass))->getAttributes(Map::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $map = $attribute->newInstance();
                    if ($map->source && is_a($class, $map->source, true)) {
                        $matched = true;
                        $mappings[] = new Mapping($targetClass, null, $map->if, $map->transform, $targetClass);
                    }
                }

                if (!$matched) {
                    $mappings[] = new Mapping($targetClass, null, null, null, $targetClass);
                }
            }

            return $this->attributesCache[$key] = $mappings;
        }

        $hasSourceMappings = (bool) $mappings;
        // skip the target's mapping of a target property that the source already maps, unless the source's mapping depends on a condition
        $sourceMappedTargets = [];
        foreach ($mappings as $mapping) {
            if (!$mapping->if) {
                $sourceMappedTargets[$mapping->target ?? $property] = true;
            }
        }

        foreach ($targetClasses as $targetClass) {
            foreach ($this->getAllProperties(new \ReflectionClass($targetClass)) as $reflProperty) {
                foreach ($reflProperty->getAttributes(Map::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $map = $attribute->newInstance();
                    if (null === $map->source) {
                        if ($hasSourceMappings || $reflProperty->getName() !== $property) {
                            continue;
                        }

                        if ($this->declaresMappings($object)) {
                            continue;
                        }
                    } elseif (isset($sourceMappedTargets[$reflProperty->getName()]) || substr($map->source, 0, strcspn($map->source, '.[?')) !== $property) {
                        continue;
                    }

                    $mappings[] = new Mapping($reflProperty->getName(), $map->source ?? $property, $map->if, $map->transform, $targetClass);
                }
            }
        }

        return $this->attributesCache[$key] = $mappings;
    }

    private function declaresMappings(object $object): bool
    {
        if (isset($this->declaresMappings[$object::class])) {
            return $this->declaresMappings[$object::class];
        }

        if (array_any($this->objectMapperMetadataFactory->create($object), self::describesASource(...))) {
            return $this->declaresMappings[$object::class] = true;
        }

        foreach ($this->getAllProperties(new \ReflectionClass($object)) as $property) {
            if (array_any($this->objectMapperMetadataFactory->create($object, $property->getName()), self::describesASource(...))) {
                return $this->declaresMappings[$object::class] = true;
            }
        }

        return $this->declaresMappings[$object::class] = false;
    }

    private static function describesASource(Mapping $mapping): bool
    {
        return null !== $mapping->target || null === $mapping->source;
    }
}
