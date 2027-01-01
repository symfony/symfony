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

use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\Exception\ExceptionInterface;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\IntersectionType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\TemplateType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\Type\WrappingTypeInterface;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;

/**
 * Enhances properties metadata based on properties' generic type.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class GenericTypePropertyMetadataLoader implements PropertyMetadataLoaderInterface
{
    public function __construct(
        private PropertyMetadataLoaderInterface $decorated,
        private TypeContextFactory $typeContextFactory,
    ) {
    }

    public function load(string $className, array $options = [], array $context = []): array
    {
        $result = $this->decorated->load($className, $options, $context);

        try {
            $variableTypes = $this->getClassVariableTypes($className, $context['original_type']);

            foreach ($result as &$metadata) {
                $type = $metadata->getType();

                // the templates of a parent class get the types that the class gives them in its "@extends" tags
                if (null !== ($name = $metadata->getName()) && property_exists($className, $name) && $className !== $declaringClassName = (new \ReflectionProperty($className, $name))->class) {
                    $type = $this->replaceVariableTypes($type, $this->typeContextFactory->createFromClassName($className, $declaringClassName)->inheritedTemplateTypes);
                }

                $type = $this->replaceVariableTypes($type, $variableTypes);

                // the templates that don't get a type have the one of their bound
                $metadata = $metadata->withType($type->map(static fn (Type $t): Type => $t instanceof TemplateType ? $t->getBound() : $t));
            }
        } catch (ExceptionInterface $e) {
            throw new UnsupportedException(\sprintf('Cannot resolve the generic types of "%s": %s', $className, $e->getMessage()), 0, $e);
        }

        return $result;
    }

    /**
     * @param class-string $className
     *
     * @return array<string, Type>
     */
    private function getClassVariableTypes(string $className, Type $type): array
    {
        $findTypeWithClassName = static function (string $className, Type $type) use (&$findTypeWithClassName): ?Type {
            if ($type instanceof UnionType || $type instanceof IntersectionType) {
                foreach ($type->getTypes() as $t) {
                    if (null !== $classType = $findTypeWithClassName($className, $t)) {
                        return $classType;
                    }
                }

                return null;
            }

            while ($type instanceof WrappingTypeInterface) {
                $baseType = $type;
                $type = $type->getWrappedType();

                if ($type instanceof ObjectType && $type->getClassName() === $className) {
                    return $baseType;
                }

                if ($baseType instanceof GenericType) {
                    foreach ($baseType->getVariableTypes() as $t) {
                        if (null !== $classType = $findTypeWithClassName($className, $t)) {
                            return $classType;
                        }
                    }
                }
            }

            return null;
        };

        if (!($classType = $findTypeWithClassName($className, $type)) instanceof GenericType) {
            return [];
        }

        $variableTypes = $classType->getVariableTypes();
        $templates = $this->typeContextFactory->createFromClassName($className)->templates;

        if (\count($templates) !== \count($variableTypes)) {
            throw new InvalidArgumentException(\sprintf('Given %d variable types in "%s", but %d templates are defined in "%2$s".', \count($variableTypes), $className, \count($templates)));
        }

        $templates = array_keys($templates);
        $classVariableTypes = [];

        foreach ($variableTypes as $i => $variableType) {
            $classVariableTypes[$templates[$i]] = $variableType;
        }

        return $classVariableTypes;
    }

    /**
     * @param array<string, Type> $variableTypes
     */
    private function replaceVariableTypes(Type $type, array $variableTypes): Type
    {
        return $type->map(static fn (Type $t): Type => $t instanceof TemplateType ? ($variableTypes[$t->getName()] ?? $t) : $t);
    }
}
