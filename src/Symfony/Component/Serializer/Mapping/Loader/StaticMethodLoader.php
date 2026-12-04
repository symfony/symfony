<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Mapping\Loader;

use Symfony\Component\Serializer\Exception\MappingException;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;

/**
 * Loads serialization metadata from a class's static loadSerializerMetadata() method.
 */
final class StaticMethodLoader implements LoaderInterface
{
    public function loadClassMetadata(ClassMetadataInterface $classMetadata): bool
    {
        $class = $classMetadata->getReflectionClass();

        if ($class->isInterface() || !$class->hasMethod('loadSerializerMetadata')) {
            return false;
        }

        $method = $class->getMethod('loadSerializerMetadata');
        if ($method->isAbstract() || $method->getDeclaringClass()->name !== $class->name) {
            return false;
        }

        if (!$method->isStatic()) {
            throw new MappingException(\sprintf('The method "%s::loadSerializerMetadata()" should be static.', $class->name));
        }

        $method->invoke(null, $classMetadata);

        return true;
    }
}
