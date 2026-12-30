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
use Symfony\Component\JsonStreamer\DataModel\Read\BackedEnumNode;
use Symfony\Component\JsonStreamer\DataModel\Read\CollectionNode;
use Symfony\Component\JsonStreamer\DataModel\Read\CompositeNode;
use Symfony\Component\JsonStreamer\DataModel\Read\DataModelNodeInterface;
use Symfony\Component\JsonStreamer\DataModel\Read\ObjectNode;
use Symfony\Component\JsonStreamer\DataModel\Read\ScalarNode;
use Symfony\Component\JsonStreamer\Exception\LogicException;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\PhpGeneratorTrait;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\WrappingTypeInterface;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Generates PHP code that reads JSON stream.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class PhpGenerator
{
    use PhpGeneratorTrait;

    public function __construct(
        private ContainerInterface $transformers,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    public function generate(DataModelNodeInterface $dataModel, bool $decodeFromStream, array $options = [], array $context = []): string
    {
        $context['indentation_level'] = 1;

        if ($decodeFromStream) {
            $context['cyclic_nodes'] = $this->collectCyclicNodes($dataModel);
        }

        $providers = $this->generateProviders($dataModel, $decodeFromStream, $context);

        $context['indentation_level'] = 0;
        $docType = str_replace('*/', '*\/', (string) $dataModel->getType());

        if ($decodeFromStream) {
            return $this->line('<?php', $context)
                .$this->line('', $context)
                .$this->line('declare(strict_types=1);', $context)
                .$this->line('', $context)
                .$this->line('/**', $context)
                .$this->line(' * @return '.$docType, $context)
                .$this->line(' */', $context)
                .$this->line('return static function (mixed $stream, \\'.ContainerInterface::class.' $transformers, \\'.LazyInstantiator::class.' $instantiator, array $options): mixed {', $context)
                .$providers
                .($this->canBeDecodedWithJsonDecode($dataModel, $decodeFromStream)
                    ? $this->line('    return '.$this->generateFloatCast($dataModel, $this->generateNullGuard($dataModel, '\\'.Decoder::class.'::decodeStream($stream, 0, null)')).';', $context)
                    : $this->line('    return $providers['.var_export($dataModel->getIdentifier(), true).']($stream, 0, null'.($this->isCyclic($dataModel, $context) ? ', []' : '').');', $context))
                .$this->line('};', $context);
        }

        return $this->line('<?php', $context)
            .$this->line('', $context)
            .$this->line('declare(strict_types=1);', $context)
            .$this->line('', $context)
            .$this->line('/**', $context)
            .$this->line(' * @return '.$docType, $context)
            .$this->line(' */', $context)
            .$this->line('return static function (string|\\Stringable $string, \\'.ContainerInterface::class.' $transformers, \\'.Instantiator::class.' $instantiator, array $options): mixed {', $context)
            .$providers
            .($this->canBeDecodedWithJsonDecode($dataModel, $decodeFromStream)
                ? $this->line('    return '.$this->generateFloatCast($dataModel, $this->generateNullGuard($dataModel, '\\'.Decoder::class.'::decodeString((string) $string)')).';', $context)
                : $this->line('    return $providers['.var_export($dataModel->getIdentifier(), true).'](\\'.Decoder::class.'::decodeString((string) $string));', $context))
            .$this->line('};', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function generateProviders(DataModelNodeInterface $node, bool $decodeFromStream, array &$context): string
    {
        if ($node instanceof ObjectNode && $node->isMock()) {
            return '';
        }

        if ($context['providers'][$node->getIdentifier()] ?? false) {
            return '';
        }

        $context['providers'][$node->getIdentifier()] = true;

        if ($this->canBeDecodedWithJsonDecode($node, $decodeFromStream)) {
            return '';
        }

        if ($node instanceof ScalarNode) {
            $accessor = $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data';
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            return $this->line('$providers['.var_export($node->getIdentifier(), true)."] = static function ($arguments) {", $context)
                .$this->line('    return '.$this->generateValueFormat($node, $this->generateNullGuard($node, $accessor)).';', $context)
                .$this->line('};', $context);
        }

        if ($node instanceof BackedEnumNode) {
            /** @var BackedEnumType $type */
            $type = $node->getType();
            $accessor = $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data';
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            return $this->line('$providers['.var_export($node->getIdentifier(), true)."] = static function ($arguments) {", $context)
                .$this->line('    $data = '.$this->generateNullGuard($node, $accessor).';', $context)
                .$this->line('    try {', $context)
                .$this->line('        $value = \\'.$type->getClassName().'::tryFrom($data);', $context)
                .$this->line('    } catch (\\TypeError) {', $context)
                .$this->line('        throw new \\'.UnexpectedValueException::class.'(\\sprintf(\'Unexpected "%s" value for "%s".\', \\get_debug_type($data), '.var_export($type->getClassName(), true).'));', $context)
                .$this->line('    }', $context)
                .$this->line('    return $value ?? throw new \\'.UnexpectedValueException::class.'(\\sprintf(\'"%s" is not a valid backing value for "%s".\', $data, '.var_export($type->getClassName(), true).'));', $context)
                .$this->line('};', $context);
        }

        if ($node instanceof CompositeNode) {
            $php = '';
            foreach ($node->getNodes() as $n) {
                if (!$this->canBeDecodedWithJsonDecode($n, $decodeFromStream)) {
                    $php .= $this->generateProviders($n, $decodeFromStream, $context);
                }
            }

            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';
            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php .= $this->line('$providers['.var_export($node->getIdentifier(), true)."] = static function ($arguments".($cyclic ? ', $nested' : '').') use ($options, $transformers, $instantiator, &$providers) {', $context);

            ++$context['indentation_level'];

            if ($cyclic) {
                $php .= $this->generateCyclicCompositeCollectionBranches($node, $context);
            }

            if ($decodeFromStream && null !== $streamedNode = $this->getNullableStreamedNode($node)) {
                // only "null" is decoded, the object or the collection is read as a stream
                $php .= $this->line('if (\\'.Decoder::class.'::isNull($stream, $offset)) {', $context)
                    .$this->line('    return \\'.Decoder::class.'::decodeStream($stream, $offset, $length);', $context)
                    .$this->line('}', $context)
                    .$this->line('return $providers['.var_export($streamedNode->getIdentifier(), true)."]($arguments".($this->isCyclic($streamedNode, $context) ? ', []' : '').');', $context);

                --$context['indentation_level'];

                return $php.$this->line('};', $context);
            }

            $php .= $decodeFromStream ? $this->line('$data = \\'.Decoder::class.'::decodeStream($stream, $offset, $length);', $context) : '';

            $conditions = \array_map(fn (DataModelNodeInterface $n): string => $this->generateCompositeNodeItemCondition($n, '$data'), $node->getNodes());
            $needsFloatCast = $this->needsFloatCast($node);
            $checkJsonLists = $decodeFromStream && $this->hasListAndOtherCollection($node);

            foreach ($node->getNodes() as $i => $n) {
                $condition = $conditions[$i];
                $value = $this->canBeDecodedWithJsonDecode($n, $decodeFromStream) ? $this->generateValueFormat($n, '$data') : '$providers['.var_export($n->getIdentifier(), true)."]($arguments".($this->isCyclic($n, $context) ? ', []' : '').')';

                // JSON integers are decoded as int
                if ($n instanceof ScalarNode && '\\is_float($data)' === $condition && $needsFloatCast) {
                    $condition = '\\is_float($data) || \\is_int($data)';
                    $value = '(float) $data';
                }

                // the enum branch must not take the values of another type that has the same check, or of a float type that takes integers
                if ($n instanceof BackedEnumNode && (\count(array_keys($conditions, $condition, true)) > 1 || ($needsFloatCast && '\\is_int($data)' === $condition))) {
                    $condition .= ' && null !== $value = \\'.$n->getType()->getClassName().'::tryFrom($data)';
                    $value = '$value';
                }

                if ($checkJsonLists && $n instanceof CollectionNode && $n->getType()->isList()) {
                    $condition .= ' && \\'.Splitter::class.'::isList($stream, $offset, $length)';
                }

                $php .= $this->line("if ($condition) {", $context)
                    .$this->line("    return $value;", $context)
                    .$this->line('}', $context);
            }

            $php .= $this->line('throw new \\'.UnexpectedValueException::class.'(\\sprintf(\'Unexpected "%s" value for "%s".\', \\get_debug_type($data), '.var_export($node->getIdentifier(), true).'));', $context);

            --$context['indentation_level'];

            return $php.$this->line('};', $context);
        }

        if ($node instanceof CollectionNode) {
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php = $this->line('$providers['.var_export($node->getIdentifier(), true)."] = static function ($arguments".($cyclic ? ', $nested' : '').') use ($options, $transformers, $instantiator, &$providers) {', $context);

            ++$context['indentation_level'];

            $collectionKeyType = $node->getType()->getCollectionKeyType();

            $arguments = $decodeFromStream ? '$stream, $data' : '$data';
            $splitMethod = match (true) {
                $node->getType()->isList() => 'splitList',
                $collectionKeyType instanceof BuiltinType && TypeIdentifier::STRING === $collectionKeyType->getTypeIdentifier() => 'splitDict',
                default => 'splitCollection',
            };

            $php .= ($decodeFromStream ? $this->line('$data = \\'.Splitter::class.'::'.$splitMethod.'($stream, $offset, $length'.($cyclic ? ', $nested' : '').');', $context) : '')
                .$this->generateTypeGuard($node, $decodeFromStream, $context)
                .$this->line("\$iterable = static function ($arguments) use (\$options, \$transformers, \$instantiator, &\$providers) {", $context)
                .$this->line('    foreach ($data as $k => $v) {', $context);

            if ($decodeFromStream) {
                $php .= $this->canBeDecodedWithJsonDecode($node->getItemNode(), $decodeFromStream)
                    ? $this->line('        yield $k => '.$this->generateFloatCast($node->getItemNode(), $this->generateValueFormat($node->getItemNode(), '\\'.Decoder::class.'::decodeStream($stream, $v[0], $v[1])')).';', $context)
                    : $this->line('        yield $k => $providers['.var_export($node->getItemNode()->getIdentifier(), true).']($stream, $v[0], $v[1]'.$this->generateNestedArgument($node, $node->getItemNode(), $context).');', $context);
            } else {
                $php .= $this->canBeDecodedWithJsonDecode($node->getItemNode(), $decodeFromStream)
                    ? $this->line('        yield $k => '.$this->generateFloatCast($node->getItemNode(), '$v').';', $context)
                    : $this->line('        yield $k => $providers['.var_export($node->getItemNode()->getIdentifier(), true).']($v);', $context);
            }

            $php .= $this->line('    }', $context)
                .$this->line('};', $context)
                .$this->line('return '.($node->getType()->isIdentifiedBy(TypeIdentifier::ARRAY) ? "\\iterator_to_array(\$iterable($arguments))" : "\$iterable($arguments)").';', $context);

            --$context['indentation_level'];

            $php .= $this->line('};', $context);

            if (!$this->canBeDecodedWithJsonDecode($node->getItemNode(), $decodeFromStream)) {
                $php .= $this->generateProviders($node->getItemNode(), $decodeFromStream, $context);
            }

            return $php;
        }

        if ($node instanceof ObjectNode) {
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php = $this->line('$providers['.var_export($node->getIdentifier(), true)."] = static function ($arguments".($cyclic ? ', $nested' : '').') use ($options, $transformers, $instantiator, &$providers) {', $context);

            ++$context['indentation_level'];

            if ($valueObjectTransformerId = $this->getValueObjectTransformerId($node->getType()->getClassName())) {
                $php .= $this->line('$data = '.$this->generateNullGuard($node, $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data').';', $context)
                    // value object transformers only get scalars
                    .$this->line('if (\\is_array($data)) {', $context)
                    .$this->line('    throw new \\'.UnexpectedValueException::class.'(\\sprintf(\'Unexpected "%s" value for "%s".\', \\get_debug_type($data), '.var_export($node->getIdentifier(), true).'));', $context)
                    .$this->line('}', $context)
                    .$this->line('return $transformers->get('.var_export($valueObjectTransformerId, true).')->reverseTransform($data, $options);', $context);

                --$context['indentation_level'];

                return $php.$this->line('};', $context);
            }

            $php .= ($decodeFromStream ? $this->line('$data = \\'.Splitter::class.'::splitDict($stream, $offset, $length'.($cyclic ? ', $nested' : '').');', $context) : '')
                .$this->generateTypeGuard($node, $decodeFromStream, $context);

            if ($decodeFromStream) {
                $php .= $this->line('return $instantiator->instantiate(\\'.$node->getType()->getClassName().'::class, static function ($object) use ($stream, $data, $options, $transformers, $instantiator, &$providers) {', $context)
                    .$this->line('    $properties = [];', $context)
                    .$this->line('    foreach ($data as $k => $v) {', $context)
                    .$this->line('        match ($k) {', $context);

                foreach ($node->getProperties() as $streamedName => $property) {
                    $subject = $node->getType()->getClassName().'::$'.$property['name'];
                    $providerPhp = '$providers['.var_export($property['value']->getIdentifier(), true).']($stream, $v[0], $v[1]'.$this->generateNestedArgument($node, $property['value'], $context).')';
                    $propertyValuePhp = match (true) {
                        $this->canBeDecodedWithJsonDecode($property['value'], $decodeFromStream) => $this->generateValueFormat($property['value'], $this->generateNullGuard($property['value'], '\\'.Decoder::class.'::decodeStream($stream, $v[0], $v[1])', $subject)),
                        $property['value']->getType()->isNullable() => $providerPhp,
                        default => '(\\'.Decoder::class.'::isNull($stream, $v[0]) ? '.$this->generateUnexpectedNullThrow($subject).' : '.$providerPhp.')',
                    };

                    // numeric streamed names are int array keys, while split dict keys are strings
                    $php .= $this->line('            '.var_export((string) $streamedName, true).' => $properties['.var_export($property['name'], true).'] = '.$property['accessor']($propertyValuePhp).',', $context);
                }

                $php .= $this->line('            default => null,', $context)
                    .$this->line('        };', $context)
                    .$this->line('    }', $context)
                    .$this->line('    foreach ($properties as $name => $value) {', $context)
                    .$this->line('        try {', $context)
                    .$this->line('            $object->{$name} = $value;', $context)
                    .$this->line('        } catch (\\TypeError $e) {', $context)
                    .$this->line('            throw new \\'.UnexpectedValueException::class.'($e->getMessage(), 0, $e);', $context)
                    .$this->line('        }', $context)
                    .$this->line('    }', $context)
                    .$this->line('});', $context);
            } else {
                $php .= $this->line('$object = new \\'.$node->getType()->getClassName().'();', $context);

                foreach ($node->getProperties() as $streamedName => $property) {
                    $quotedStreamedName = var_export($streamedName, true);
                    $propertyValuePhp = $this->generateNullGuard($property['value'], "\$data[$quotedStreamedName]", $node->getType()->getClassName().'::$'.$property['name']);
                    if (!$this->canBeDecodedWithJsonDecode($property['value'], $decodeFromStream)) {
                        $propertyValuePhp = '$providers['.var_export($property['value']->getIdentifier(), true)."]($propertyValuePhp)";
                    }

                    $php .= $this->line("if (\\array_key_exists($quotedStreamedName, \$data)) {", $context)
                        .$this->line('    $value = '.$property['accessor']($propertyValuePhp).';', $context)
                        .$this->line('    try {', $context)
                        .$this->line('        $object->{'.var_export($property['name'], true).'} = $value;', $context)
                        .$this->line('    } catch (\\TypeError $e) {', $context)
                        .$this->line('        throw new \\'.UnexpectedValueException::class.'($e->getMessage(), 0, $e);', $context)
                        .$this->line('    }', $context)
                        .$this->line('}', $context);
                }

                $php .= $this->line('return $object;', $context);
            }

            --$context['indentation_level'];

            $php .= $this->line('};', $context);

            foreach ($node->getProperties() as $streamedName => $property) {
                if (!$this->canBeDecodedWithJsonDecode($property['value'], $decodeFromStream)) {
                    $php .= $this->generateProviders($property['value'], $decodeFromStream, $context);
                }
            }

            return $php;
        }

        throw new LogicException(\sprintf('Unexpected "%s" data model node.', $node::class));
    }

    private function generateValueFormat(DataModelNodeInterface $node, string $accessor): string
    {
        if ($node instanceof ScalarNode) {
            /** @var BuiltinType $type */
            $type = $node->getType();

            return match (true) {
                TypeIdentifier::NULL === $type->getTypeIdentifier() => 'null',
                TypeIdentifier::OBJECT === $type->getTypeIdentifier() => "(object) $accessor",
                default => $accessor,
            };
        }

        return $accessor;
    }

    /**
     * @param string|null $subject what the value is read for, the node identifier when null
     */
    private function generateNullGuard(DataModelNodeInterface $node, string $accessor, ?string $subject = null): string
    {
        if ($node->getType()->isNullable()) {
            return $accessor;
        }

        return "($accessor ?? ".$this->generateUnexpectedNullThrow($subject ?? $node->getIdentifier()).')';
    }

    private function generateFloatCast(DataModelNodeInterface $node, string $accessor): string
    {
        return $this->needsFloatCast($node) ? "(\\is_int(\$value = $accessor) ? (float) \$value : \$value)" : $accessor;
    }

    /**
     * json_decode() returns an int for a number without fractional part, so a type that accepts float but not int must cast it.
     */
    private function needsFloatCast(DataModelNodeInterface $node): bool
    {
        $needsFloatCast = false;

        foreach ($node instanceof CompositeNode ? $node->getNodes() : [$node] as $n) {
            if (!$n instanceof ScalarNode) {
                continue;
            }

            if ($n->getType()->isIdentifiedBy(TypeIdentifier::INT)) {
                return false;
            }

            $needsFloatCast = $needsFloatCast || $n->getType()->isIdentifiedBy(TypeIdentifier::FLOAT);
        }

        return $needsFloatCast;
    }

    private function generateUnexpectedNullThrow(string $subject): string
    {
        return 'throw new \\'.UnexpectedValueException::class.'('.var_export(\sprintf('Unexpected "null" value for "%s".', $subject), true).')';
    }

    /**
     * Ensures that the data of an object or a collection node can be split or iterated.
     *
     * @param array<string, mixed> $context
     */
    private function generateTypeGuard(DataModelNodeInterface $node, bool $decodeFromStream, array $context): string
    {
        // "Splitter" returns null for a JSON null, and throws for any other non splittable value
        $condition = $decodeFromStream ? 'null === $data' : '!\\is_array($data)';

        return $this->line("if ($condition) {", $context)
            .$this->line('    throw new \\'.UnexpectedValueException::class.'(\\sprintf(\'Unexpected "%s" value for "%s".\', \\get_debug_type($data), '.var_export($node->getIdentifier(), true).'));', $context)
            .$this->line('}', $context);
    }

    /**
     * Returns the object or collection node of a "null|object" or "null|collection" composite node.
     */
    private function getNullableStreamedNode(CompositeNode $node): ?DataModelNodeInterface
    {
        $nodes = $node->getNodes();
        if (2 !== \count($nodes)) {
            return null;
        }

        foreach ([0, 1] as $i) {
            if ($nodes[$i]->getType()->isIdentifiedBy(TypeIdentifier::NULL) && ($nodes[1 - $i] instanceof ObjectNode || $nodes[1 - $i] instanceof CollectionNode)) {
                return $nodes[1 - $i];
            }
        }

        return null;
    }

    private function generateCompositeNodeItemCondition(DataModelNodeInterface $node, string $accessor): string
    {
        $type = $node->getType();

        if ($type->isIdentifiedBy(TypeIdentifier::NULL)) {
            return "null === $accessor";
        }

        if ($type->isIdentifiedBy(TypeIdentifier::TRUE)) {
            return "true === $accessor";
        }

        if ($type->isIdentifiedBy(TypeIdentifier::FALSE)) {
            return "false === $accessor";
        }

        if ($type->isIdentifiedBy(TypeIdentifier::MIXED)) {
            return 'true';
        }

        if ($type instanceof CollectionType) {
            return $type->isList() ? "\\is_array($accessor) && \\array_is_list($accessor)" : "\\is_array($accessor)";
        }

        while ($type instanceof WrappingTypeInterface) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof BackedEnumType) {
            return '\\is_'.$type->getBackingType()->getTypeIdentifier()->value."($accessor)";
        }

        if ($node instanceof ObjectNode && $valueObjectTransformerId = $this->getValueObjectTransformerId($node->getType()->getClassName())) {
            $valueObjectTransformer = $this->transformers->get($valueObjectTransformerId);
            $typeIdentifier = $valueObjectTransformer::getStreamValueType()->getTypeIdentifier();

            return match ($typeIdentifier) {
                TypeIdentifier::INT => "\\is_int($accessor)",
                TypeIdentifier::FLOAT => "\\is_float($accessor)",
                TypeIdentifier::BOOL => "\\is_bool($accessor)",
                TypeIdentifier::TRUE => "true === $accessor",
                TypeIdentifier::FALSE => "false === $accessor",
                TypeIdentifier::STRING => "\\is_string($accessor)",
                TypeIdentifier::NULL => "null === $accessor",
                default => throw new LogicException(\sprintf('Expected "%s" stream value type to be one of "%s", but got "%s".', $valueObjectTransformer::class, implode('", "', ['int', 'float', 'bool', 'true', 'false', 'string', 'null']), $typeIdentifier->value)),
            };
        }

        if ($type->isIdentifiedBy(TypeIdentifier::OBJECT)) {
            return "\\is_array($accessor)";
        }

        if ($type instanceof BuiltinType) {
            return '\\is_'.$type->getTypeIdentifier()->value."($accessor)";
        }

        throw new LogicException(\sprintf('Unexpected "%s" type.', $type::class));
    }

    /**
     * Generates the branches of a composite provider for a JSON collection that a split already described.
     *
     * Decoding the collection to evaluate the conditions would make each level read all the nested ones again,
     * so the conditions are evaluated on an array that is a list when the collection would be decoded as a list. When the union also has another collection, the array is a list only for JSON arrays.
     *
     * @param array<string, mixed> $context
     */
    private function generateCyclicCompositeCollectionBranches(CompositeNode $node, array $context): string
    {
        $hasList = false;
        foreach ($node->getNodes() as $n) {
            $hasList = $hasList || ($n->getType() instanceof CollectionType && $n->getType()->isList());
        }

        $isList = '\'[\' === stream_get_contents($stream, 1, $offset)';
        if (!$this->hasListAndOtherCollection($node)) {
            $isList .= ' || \\'.Splitter::class.'::hasListKeys($stream, $offset, $length, $nested)';
        }

        $php = $this->line('if ($nested) {', $context)
            // "json_decode" fails on collections nested this deep
            .$this->line('    if (512 <= $nested[2]) {', $context)
            .$this->line('        throw new \\'.UnexpectedValueException::class.'(\'JSON is not valid: Maximum stack depth exceeded\');', $context)
            .$this->line('    }', $context)
            .$this->line('    $data = '.($hasList ? $isList.' ? [] : [1 => 1]' : '[]').';', $context);

        foreach ($node->getNodes() as $n) {
            $value = $this->canBeDecodedWithJsonDecode($n, true)
                ? $this->generateValueFormat($n, '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)')
                : '$providers['.var_export($n->getIdentifier(), true).']($stream, $offset, $length'.($this->isCyclic($n, $context) ? ', $nested' : '').')';

            $php .= $this->line('    if ('.$this->generateCompositeNodeItemCondition($n, '$data').') {', $context)
                .$this->line("        return $value;", $context)
                .$this->line('    }', $context);
        }

        return $php
            .$this->line('    throw new \\'.UnexpectedValueException::class.'('.var_export(\sprintf('Unexpected "array" value for "%s".', $node->getIdentifier()), true).');', $context)
            .$this->line('}', $context);
    }

    /**
     * Tells if a union has a list and another collection.
     *
     * When reading a stream, JSON objects then go to the other collection, as lists can only be split from JSON arrays.
     */
    private function hasListAndOtherCollection(CompositeNode $node): bool
    {
        $hasList = $hasOtherCollection = false;
        foreach ($node->getNodes() as $n) {
            if ($n instanceof CollectionNode) {
                $hasList = $hasList || $n->getType()->isList();
                $hasOtherCollection = $hasOtherCollection || !$n->getType()->isList();
            }
        }

        return $hasList && $hasOtherCollection;
    }

    /**
     * Generates the argument that passes the description of a nested collection to the provider of a cyclic node.
     *
     * @param array<string, mixed> $context
     */
    private function generateNestedArgument(DataModelNodeInterface $parent, DataModelNodeInterface $child, array $context): string
    {
        if (!$this->isCyclic($child, $context)) {
            return '';
        }

        return $this->isCyclic($parent, $context) ? ', $v[2]' : ', []';
    }

    /**
     * Tells if the node can contain itself, such as a class that refers to itself.
     *
     * The stream providers of such nodes track the collections nested in what they split, so that splitting them
     * in turn skips the collections already read, as reading them again at each level would make the cost grow with the depth.
     *
     * @param array<string, mixed> $context
     */
    private function isCyclic(DataModelNodeInterface $node, array $context): bool
    {
        return isset($context['cyclic_nodes'][$node->getIdentifier()]);
    }

    /**
     * @return array<string, true>
     */
    private function collectCyclicNodes(DataModelNodeInterface $dataModel): array
    {
        $objectNodes = [];
        $nodes = [];
        $pending = [$dataModel];

        while ($node = array_pop($pending)) {
            if ($node instanceof ObjectNode && !$node->isMock()) {
                $objectNodes[$node->getIdentifier()] = $node;
            }

            if (!isset($nodes[$node->getIdentifier()]) || ($node instanceof ObjectNode && !$node->isMock())) {
                $nodes[$node->getIdentifier()] = $node;
                array_push($pending, ...$this->getChildNodes($node));
            }
        }

        $cyclicNodes = [];

        foreach ($nodes as $identifier => $node) {
            $visited = [];
            $pending = $this->getChildNodes($objectNodes[$identifier] ?? $node);

            while ($child = array_pop($pending)) {
                if (isset($visited[$childIdentifier = $child->getIdentifier()])) {
                    continue;
                }

                if ($childIdentifier === $identifier) {
                    $cyclicNodes[$identifier] = true;

                    break;
                }

                $visited[$childIdentifier] = true;
                array_push($pending, ...$this->getChildNodes($objectNodes[$childIdentifier] ?? $child));
            }
        }

        return $cyclicNodes;
    }

    /**
     * @return list<DataModelNodeInterface>
     */
    private function getChildNodes(DataModelNodeInterface $node): array
    {
        return match (true) {
            $node instanceof CompositeNode => $node->getNodes(),
            $node instanceof CollectionNode => [$node->getItemNode()],
            $node instanceof ObjectNode => array_column($node->getProperties(), 'value'),
            default => [],
        };
    }

    /**
     * Determines if the $node can be decoded using a simple "json_decode".
     */
    private function canBeDecodedWithJsonDecode(DataModelNodeInterface $node, bool $decodeFromStream): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if (!$this->canBeDecodedWithJsonDecode($n, $decodeFromStream)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof CollectionNode) {
            // json_decode() returns arrays, while collection objects are read as generators
            if ($decodeFromStream || $node->getType()->isIdentifiedBy(TypeIdentifier::OBJECT)) {
                return false;
            }

            return !$this->needsFloatCast($node->getItemNode()) && $this->canBeDecodedWithJsonDecode($node->getItemNode(), $decodeFromStream);
        }

        if ($node instanceof ObjectNode) {
            return false;
        }

        if ($node instanceof BackedEnumNode) {
            return false;
        }

        if ($node instanceof ScalarNode) {
            return !$node->getType()->isIdentifiedBy(TypeIdentifier::OBJECT);
        }

        return true;
    }
}
