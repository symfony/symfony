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
        $targetClasses = $this->getClosestTargetClasses($class);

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

        $sourceClassMappings = null;
        foreach ($targetClasses as $targetClass) {
            $sourceDeclaresTarget = array_any($sourceClassMappings ??= $this->objectMapperMetadataFactory->create($object), static fn (Mapping $m): bool => $m->target === $targetClass);
            foreach ($this->getAllProperties(new \ReflectionClass($targetClass)) as $reflProperty) {
                foreach ($reflProperty->getAttributes(Map::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $map = $attribute->newInstance();
                    if (null === $map->source) {
                        if ($hasSourceMappings || $sourceDeclaresTarget || $reflProperty->getName() !== $property || ($map->target ?? $property) !== $property) {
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

    /**
     * Returns the targets of the source class, or of its closest parent class listed in the class map.
     *
     * The targets listed for a parent class are kept only when they declare a #[Map(source: ...)] matching the source class.
     * The other ones come from a #[Map(target: ...)] declared on the parent class, whose condition and transform do not apply to its subclasses.
     *
     * @param class-string $class
     *
     * @return list<class-string>
     */
    private function getClosestTargetClasses(string $class): array
    {
        if (isset($this->classMap[$class])) {
            return (array) $this->classMap[$class];
        }

        foreach (class_parents($class) as $parent) {
            $targetClasses = array_filter((array) ($this->classMap[$parent] ?? []), static fn (string $targetClass): bool => array_any(
                (new \ReflectionClass($targetClass))->getAttributes(Map::class, \ReflectionAttribute::IS_INSTANCEOF),
                static fn (\ReflectionAttribute $attribute): bool => ($source = $attribute->newInstance()->source) && is_a($class, $source, true),
            ));

            if ($targetClasses) {
                return array_values($targetClasses);
            }
        }

        return [];
    }
}
