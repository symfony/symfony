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

/**
 * @internal
 */
trait ClassHierarchyTrait
{
    /**
     * Returns all properties from a class including private properties from parent classes.
     *
     * @return \ReflectionProperty[]
     */
    private function getAllProperties(\ReflectionClass $refl): array
    {
        $properties = [];
        $seenNames = [];

        do {
            foreach ($refl->getProperties() as $property) {
                $name = $property->getName();
                if (isset($seenNames[$name])) {
                    continue;
                }
                $seenNames[$name] = true;
                $properties[] = $property;
            }
        } while ($refl = $refl->getParentClass());

        return $properties;
    }

    /**
     * Gets a property from a class or its parent hierarchy.
     */
    private function getPropertyFromHierarchy(\ReflectionClass $refl, string $propertyName): ?\ReflectionProperty
    {
        do {
            if ($refl->hasProperty($propertyName)) {
                return $refl->getProperty($propertyName);
            }
        } while ($refl = $refl->getParentClass());

        return null;
    }

    /**
     * Gets the class a property is typed with, resolving self and parent against the class that declares the property.
     */
    private function getPropertyClass(\ReflectionClass $refl, string $propertyName): ?string
    {
        return ($property = $this->getPropertyFromHierarchy($refl, $propertyName)) ? $this->getDeclaredClass($property) : null;
    }

    /**
     * Returns the class named by the declared type of the property or parameter, with self and parent resolved.
     */
    private function getDeclaredClass(\ReflectionProperty|\ReflectionParameter $reflector): ?string
    {
        $type = $reflector->getType();

        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return match (strtolower($type->getName())) {
            'self' => $reflector->getDeclaringClass()->getName(),
            'parent' => ($parent = $reflector->getDeclaringClass()->getParentClass()) ? $parent->getName() : $type->getName(),
            default => $type->getName(),
        };
    }
}
