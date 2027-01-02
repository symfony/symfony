<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Read;

use Psr\Container\ContainerInterface;
use Symfony\Component\Config\ConfigCacheFactoryInterface;
use Symfony\Component\JsonStreamer\DataModel\Read\BackedEnumNode;
use Symfony\Component\JsonStreamer\DataModel\Read\CollectionNode;
use Symfony\Component\JsonStreamer\DataModel\Read\CompositeNode;
use Symfony\Component\JsonStreamer\DataModel\Read\DataModelNodeInterface;
use Symfony\Component\JsonStreamer\DataModel\Read\ObjectNode;
use Symfony\Component\JsonStreamer\DataModel\Read\ScalarNode;
use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\Exception\RuntimeException;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\Exception\UnsupportedException;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoaderInterface;
use Symfony\Component\JsonStreamer\StreamerDumper;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\IntersectionType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Generates and writes stream readers PHP files.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class StreamReaderGenerator
{
    private const MAX_GENERIC_DEPTH = 512;
    private const MAX_GENERIC_TYPE_LENGTH = 65536;

    private StreamerDumper $dumper;
    private ?PhpGenerator $phpGenerator = null;

    public function __construct(
        private PropertyMetadataLoaderInterface $propertyMetadataLoader,
        private ContainerInterface $transformers,
        private string $streamReadersDir,
        ?ConfigCacheFactoryInterface $cacheFactory = null,
    ) {
        $this->dumper = new StreamerDumper($propertyMetadataLoader, $streamReadersDir, $cacheFactory);
    }

    /**
     * Generates and writes a stream reader PHP file and return its path.
     *
     * @param array<string, mixed> $options
     */
    public function generate(Type $type, bool $decodeFromStream, array $options = []): string
    {
        $path = $this->getPath($type, $decodeFromStream, $options);

        $generateContent = function () use ($type, $decodeFromStream, $options): string {
            $this->phpGenerator ??= new PhpGenerator($this->transformers);

            return $this->phpGenerator->generate($this->createDataModel($type, $options), $decodeFromStream, $options);
        };

        $this->dumper->dump($type, $path, $generateContent);

        return $path;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function getPath(Type $type, bool $decodeFromStream, array $options = []): string
    {
        return \sprintf('%s%s%s.%s%s.php', $this->streamReadersDir, \DIRECTORY_SEPARATOR, hash('xxh128', StreamerDumper::FORMAT_VERSION.$type), self::cacheVariant($options), $decodeFromStream ? '.stream' : '');
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function cacheVariant(array $options): string
    {
        $variant = $options['cache_variant'] ?? 'json';

        // the value ends up in the cache file name, before the ".stream" marker,
        // so it must neither reach the filesystem unchecked nor shadow that marker
        if (!\is_string($variant) || !preg_match('/^[a-zA-Z0-9_-]++$/D', $variant)) {
            throw new InvalidArgumentException(\sprintf('The "cache_variant" option must match "[a-zA-Z0-9_-]+", "%s" given.', \is_string($variant) ? $variant : get_debug_type($variant)));
        }

        return $variant;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    private function createDataModel(Type $type, array $options = [], array &$context = []): DataModelNodeInterface
    {
        $context['original_type'] ??= $type;

        if ($type instanceof IntersectionType) {
            // a collection is streamed the same way whatever else it implements, e.g. "Collection<int, Foo>&Selectable<int, Foo>"
            if ($collectionType = array_find($type->getTypes(), static fn (Type $t): bool => $t instanceof CollectionType && $t->getWrappedType() instanceof GenericType && $t->isIdentifiedBy(\Traversable::class))) {
                return $this->createDataModel($collectionType, $options, $context);
            }

            throw new UnsupportedException(\sprintf('Intersection types are not supported ("%s").', (string) $type));
        }

        if ($type instanceof UnionType) {
            // types sharing the same runtime check cannot be told apart, so they are merged into a single one
            if (\count($types = self::mergeIndistinguishableTypes($type->getTypes())) < \count($type->getTypes())) {
                return $this->createDataModel(1 === \count($types) ? $types[0] : Type::union(...$types), $options, $context);
            }

            $nodes = [];
            foreach ($type->getTypes() as $t) {
                $nodes[] = $this->createDataModel($t, $options, $context);
            }

            return new CompositeNode($nodes);
        }

        if ($type instanceof BuiltinType) {
            return new ScalarNode($type);
        }

        if ($type instanceof BackedEnumType) {
            return new BackedEnumNode($type);
        }

        $genericType = null;

        if ($type instanceof GenericType) {
            $genericType = $type;
            $type = $type->getWrappedType();
        }

        if ($type instanceof ObjectType && !$type instanceof EnumType) {
            $typeString = (string) ($genericType ?? $type);
            $className = $type->getClassName();

            if ($context['generated_classes'][$typeString] ??= false) {
                return ObjectNode::createMock($genericType ?? $type);
            }

            $propertiesNodes = [];
            $context['generated_classes'][$typeString] = true;

            $propertiesMetadata = $this->propertyMetadataLoader->load($className, $options, $genericType ? ['original_type' => $genericType] + $context : $context);

            if ($genericType) {
                $context['generic_depths'][$className] ??= 0;

                // a class that contains itself with growing generic types would be expanded forever
                if (++$context['generic_depths'][$className] > self::MAX_GENERIC_DEPTH || \strlen($typeString) > self::MAX_GENERIC_TYPE_LENGTH) {
                    throw new UnsupportedException(\sprintf('"%s" contains itself with generic types that keep growing, which is not supported.', $className));
                }
            }

            foreach ($propertiesMetadata as $streamedName => $propertyMetadata) {
                if (!$name = $propertyMetadata->getName()) {
                    continue;
                }

                if (property_exists($className, $name) && ($propertyReflection = new \ReflectionProperty($className, $name))->isVirtual() && !$propertyReflection->hasHook(\PropertyHookType::Set)) {
                    continue;
                }

                $propertiesNodes[$streamedName] = [
                    'name' => $propertyMetadata->getName(),
                    'value' => $this->createDataModel($propertyMetadata->getType(), $options, $context),
                    'accessor' => static function (string $accessor) use ($propertyMetadata, $className, $name): string {
                        foreach ($propertyMetadata->getValueTransformers() as $i => $valueTransformer) {
                            if (\is_string($valueTransformer)) {
                                $accessor = '$transformers->get('.var_export($valueTransformer, true).")->transform($accessor, \$options)";

                                continue;
                            }

                            try {
                                $functionReflection = new \ReflectionFunction($valueTransformer);
                            } catch (\ReflectionException $e) {
                                throw new RuntimeException($e->getMessage(), $e->getCode(), $e);
                            }

                            if ($functionReflection->isAnonymous()) {
                                throw new RuntimeException(\sprintf('Cannot generate accessor for anonymous function "%s".', $functionReflection->getName()));
                            }

                            $functionName = !$functionReflection->getClosureCalledClass()
                                ? $functionReflection->getName()
                                : \sprintf('%s::%s', $functionReflection->getClosureCalledClass()->getName(), $functionReflection->getName());
                            // only the first value transformer gets the decoded JSON value, which is not checked yet
                            $parameterReflection = $functionReflection->getParameters()[0] ?? null;
                            if (0 === $i && !$parameterReflection?->isPassedByReference() && null !== $typeCheck = self::generateTypeCheck($parameterReflection?->getType(), '$input')) {
                                // the first check assigns the value, so that the accessor is evaluated once
                                $typeCheck = substr_replace($typeCheck, "(\$input = $accessor)", strpos($typeCheck, '$input'), \strlen('$input'));
                                $accessor = "($typeCheck ? \$input : throw new \\".UnexpectedValueException::class."(\\sprintf('Unexpected \"%s\" value for \"%s\".', \\get_debug_type(\$input), ".var_export($className.'::$'.$name, true).')))';
                            }

                            $arguments = $functionReflection->isUserDefined() ? "$accessor, \$options" : $accessor;

                            $accessor = "$functionName($arguments)";
                        }

                        return $accessor;
                    },
                ];
            }

            if ($genericType) {
                --$context['generic_depths'][$className];
            }

            return new ObjectNode($genericType ?? $type, $propertiesNodes);
        }

        if ($type instanceof CollectionType) {
            $itemNode = $this->createDataModel($type->getCollectionValueType(), $options, $context);
            $shapeNodes = [];

            // the item node merges the types of all the values, while the key tells which one a value has
            if ($type instanceof ArrayShapeType && !$itemNode instanceof ScalarNode) {
                $nodes = [];
                foreach ($itemNode instanceof CompositeNode ? $itemNode->getNodes() : [$itemNode] as $node) {
                    $nodes[$node->getIdentifier()] = $node;
                }

                foreach ($type->getShape() as $key => $value) {
                    $shapeNodes[$key] = $nodes[(string) $value['type']] ?? $this->createDataModel($value['type'], $options, $context);
                }
            }

            return new CollectionNode($type, $itemNode, $shapeNodes);
        }

        throw new UnsupportedException(\sprintf('"%s" type is not supported.', (string) $type));
    }

    private static function generateTypeCheck(?\ReflectionType $type, string $value): ?string
    {
        if ($type instanceof \ReflectionUnionType) {
            $checks = [];
            foreach ($type->getTypes() as $t) {
                if (null === $check = self::generateTypeCheck($t, $value)) {
                    return null;
                }

                $checks[] = $check;
            }

            return '('.implode(' || ', $checks).')';
        }

        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        $check = match ($name = $type->getName()) {
            'string', 'int', 'bool', 'array', 'object', 'iterable', 'callable' => "\\is_$name($value)",
            // ints are accepted for floats, even with strict types
            'float' => "(\\is_float($value) || \\is_int($value))",
            'true', 'false', 'null' => "$name === $value",
            default => null,
        };

        return null !== $check && 'null' !== $name && $type->allowsNull() ? "(null === $value || $check)" : $check;
    }

    /**
     * Merges generic objects of the same class, and collections that have the same key type and are all lists or all not lists.
     *
     * @param list<Type> $types
     *
     * @return list<Type>
     */
    private static function mergeIndistinguishableTypes(array $types): array
    {
        $groups = $genericTypes = [];
        foreach ($types as $i => $type) {
            $genericType = $type instanceof CollectionType ? $type->getWrappedType() : $type;

            // once merged, "object" would replace class names, which are needed to read objects
            if (!$genericType instanceof GenericType || array_filter($genericType->getVariableTypes(), static fn (Type $t): bool => $t->isSatisfiedBy(static fn (Type $t): bool => $t instanceof BuiltinType && TypeIdentifier::OBJECT === $t->getTypeIdentifier()))) {
                $groups[$i] = [$type];

                continue;
            }

            $groupKey = $genericType->getWrappedType().'<'.\count($genericType->getVariableTypes());
            if ($type instanceof CollectionType) {
                // lists are told apart from the other arrays, so they are not merged with them
                $groupKey .= ' '.$type->getCollectionKeyType().($type->isList() ? ' list' : '');
            }

            $groups[$groupKey][] = $type;
            $genericTypes[$groupKey][] = $genericType;
        }

        $mergedTypes = [];
        foreach ($groups as $groupKey => $group) {
            if (1 === \count($group)) {
                $mergedTypes[] = $group[0];

                continue;
            }

            $variableTypes = [];
            foreach (array_keys($genericTypes[$groupKey][0]->getVariableTypes()) as $i) {
                $variableTypes[] = CollectionType::mergeCollectionValueTypes(\array_map(static function (GenericType $t) use ($i): Type {
                    $variableType = $t->getVariableTypes()[$i];

                    // "never" and "void" cannot be part of a union
                    return $variableType->isIdentifiedBy(TypeIdentifier::NEVER, TypeIdentifier::VOID) ? Type::null() : $variableType;
                }, $genericTypes[$groupKey]));
            }

            $genericType = Type::generic($genericTypes[$groupKey][0]->getWrappedType(), ...$variableTypes);
            $mergedTypes[] = $group[0] instanceof CollectionType ? new CollectionType($genericType, $group[0]->isList()) : $genericType;
        }

        return $mergedTypes;
    }
}
