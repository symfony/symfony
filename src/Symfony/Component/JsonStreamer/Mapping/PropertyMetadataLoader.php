<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Mapping;

use Symfony\Component\JsonStreamer\Exception\RuntimeException;
use Symfony\Component\JsonStreamer\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\Exception\ExceptionInterface as TypeInfoExceptionInterface;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolverInterface;

/**
 * Loads basic properties stream reading/writing metadata for a given $className.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class PropertyMetadataLoader implements PropertyMetadataLoaderInterface
{
    public function __construct(
        private readonly TypeResolverInterface $typeResolver,
    ) {
    }

    public function load(string $className, array $options = [], array $context = []): array
    {
        $result = [];

        try {
            $classReflection = new \ReflectionClass($className);
        } catch (\ReflectionException $e) {
            throw new RuntimeException($e->getMessage(), $e->getCode(), $e);
        }

        foreach ($classReflection->getProperties() as $reflectionProperty) {
            if (!$reflectionProperty->isPublic() || $reflectionProperty->isStatic()) {
                continue;
            }

            $name = $streamedName = $reflectionProperty->getName();

            try {
                $type = $this->typeResolver->resolve($reflectionProperty);
            } catch (TypeInfoExceptionInterface $e) {
                throw new UnsupportedException(\sprintf('Cannot resolve the type of "%s::$%s": "%s"', $className, $name, $e->getMessage()), 0, $e);
            }

            $result[$streamedName] = new PropertyMetadata($name, $type);
        }

        return $result;
    }
}
