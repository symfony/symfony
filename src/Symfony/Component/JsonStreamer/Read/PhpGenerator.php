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
use Symfony\Component\JsonStreamer\Exception\InvalidStreamException;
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
        $context['object_nodes'] = $this->collectObjectNodes($dataModel);
        $context['cyclic_nodes'] = $decodeFromStream ? $this->collectCyclicNodes($dataModel, $context['object_nodes']) : [];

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
                .($this->canBeDecodedWithJsonDecode($dataModel, false)
                    ? $this->line('    return '.$this->generateFloatCast($dataModel, $this->generateNullGuard($dataModel, '\\'.Decoder::class.'::decodeStream($stream, 0, null)')).';', $context)
                    : $this->line('    return $providers['.var_export($dataModel->getIdentifier(), true).']($stream, 0, null'.($this->isCyclic($dataModel, $context) ? ', [], false' : '').');', $context))
                .$this->line('};', $context);
        }

        return $this->line('<?php', $context)
            .$this->line('', $context)
            .$this->line('declare(strict_types=1);', $context)
            .$this->line('', $context)
            .$this->line('/**', $context)
            .$this->line(' * @return '.$docType, $context)
            .$this->line(' */', $context)
            .$this->line('return static function (string|\\Stringable $string, \\'.ContainerInterface::class.' $transformers, array $options): mixed {', $context)
            .$providers
            .($this->canBeDecodedWithJsonDecode($dataModel, true)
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
            if (!isset($context['object_nodes'][$node->getIdentifier()])) {
                return '';
            }

            $node = $context['object_nodes'][$node->getIdentifier()];
        }

        $providerAccessor = $this->providerAccessor($node, $context);

        if ($context['providers'][$providerAccessor] ?? false) {
            return '';
        }

        $context['providers'][$providerAccessor] = true;

        $denormalize = $context['denormalize'] ?? false;
        $keepDecodedCollections = !$decodeFromStream && !$denormalize;
        $uses = match (true) {
            $decodeFromStream => '$options, $transformers, $instantiator, &$providers',
            $denormalize => '$options, $transformers, &$denormalizers',
            default => '$options, $transformers, &$providers',
        };

        if ($this->canBeDecodedWithJsonDecode($node, $keepDecodedCollections)) {
            return '';
        }

        if ($node instanceof ScalarNode) {
            $accessor = $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data';
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            return $this->line("$providerAccessor = static function ($arguments) {", $context)
                .$this->line('    return '.$this->generateValueFormat($node, $this->generateNullGuard($node, $accessor)).';', $context)
                .$this->line('};', $context);
        }

        if ($node instanceof BackedEnumNode) {
            /** @var BackedEnumType $type */
            $type = $node->getType();
            $accessor = $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data';
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';

            return $this->line("$providerAccessor = static function ($arguments) {", $context)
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
                if (!$this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections)) {
                    $php .= $this->generateProviders($n, $decodeFromStream, $context);
                }
            }

            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';
            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php .= $this->line("$providerAccessor = static function ($arguments".($cyclic ? ', $nested, $decoded' : '').") use ($uses) {", $context);

            ++$context['indentation_level'];

            if ($decodeFromStream && null !== $streamedNode = $this->getNullableStreamedNode($node)) {
                // only "null" is decoded, the object or the collection is read as a stream
                $php .= $this->line('if (\\'.Decoder::class.'::isNull($stream, $offset)) {', $context)
                    .$this->line('    return \\'.Decoder::class.'::decodeStream($stream, $offset, $length);', $context)
                    .$this->line('}', $context)
                    .$this->line('return '.$this->providerAccessor($streamedNode, $context)."($arguments".($this->isCyclic($streamedNode, $context) ? ($cyclic ? ', $nested, $decoded' : ', [], false') : '').');', $context);

                --$context['indentation_level'];

                return $php.$this->line('};', $context);
            }

            $conditions = \array_map(fn (DataModelNodeInterface $n): string => $this->generateCompositeNodeItemCondition($n, '$data', $denormalize), $node->getNodes());
            $needsFloatCast = $this->needsFloatCast($node);
            $checkJsonLists = $decodeFromStream && $this->hasListAndOtherCollection($node);

            if ($cyclic) {
                $php .= $this->generateDescribedCollectionBranches($node, $conditions, $context);
            }

            $php .= $decodeFromStream ? $this->line('$data = \\'.Decoder::class.'::decodeStream($stream, $offset, $length);', $context) : '';

            $emptyValue = null;

            foreach ($node->getNodes() as $i => $n) {
                $condition = $conditions[$i];
                $value = $this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections) ? $this->generateValueFormat($n, '$data') : $this->providerAccessor($n, $context)."($arguments".($decodeFromStream && $this->isCyclic($n, $context) ? ($cyclic ? ', $nested, true' : ', [], true') : '').')';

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

                if ('$data instanceof \\stdClass' === $condition) {
                    $emptyValue ??= $value;
                }

                $php .= $this->line("if ($condition) {", $context)
                    .$this->line("    return $value;", $context)
                    .$this->line('}', $context);
            }

            if (null !== $emptyValue) {
                $php .= $this->line('if ([] === $data) {', $context)
                    .$this->line("    return $emptyValue;", $context)
                    .$this->line('}', $context);
            }

            $php .= $this->line($this->generateUnexpectedValueThrow($node, '$data').';', $context);

            --$context['indentation_level'];

            return $php.$this->line('};', $context);
        }

        if ($node instanceof CollectionNode) {
            $itemNode = $node->getItemNode();
            $shapeNodes = $node->getShapeNodes();
            $itemNodes = [$itemNode, ...array_values($shapeNodes)];
            $readAtOnce = $decodeFromStream ? \array_map(fn (DataModelNodeInterface $n): bool => $this->isStructured($n) && $this->canBeReadAtOnce($n, $context['object_nodes']), $itemNodes) : [];

            if (\in_array(true, $readAtOnce, true)) {
                $uses .= ', &$readers';
            }

            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';
            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php = $this->line("$providerAccessor = static function ($arguments".($cyclic ? ', $nested, $decoded' : '').") use ($uses) {", $context);

            ++$context['indentation_level'];

            $collectionKeyType = $node->getType()->getCollectionKeyType();
            $splitMethod = match (true) {
                $node->getType()->isList() => 'splitList',
                $collectionKeyType instanceof BuiltinType && TypeIdentifier::STRING === $collectionKeyType->getTypeIdentifier() => 'splitDict',
                default => 'splitCollection',
            };

            $decodeItems = $decodeFromStream && !$cyclic && array_all($itemNodes, fn (DataModelNodeInterface $n): bool => $this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections));
            if ($decodeFromStream) {
                if ($decodeItems) {
                    $dict = match ($splitMethod) {
                        'splitList' => 'false',
                        'splitDict' => 'true',
                        default => 'null',
                    };
                    $split = 'decodeCollection($stream, $offset, $length, '.$dict.')';
                } else {
                    $split = $splitMethod.'($stream, $offset, $length'.($cyclic ? ', $nested' : '').')';
                }

                $php .= $this->line('$data = \\'.Splitter::class.'::'.$split.';', $context)
                    .$this->generateTypeGuard($node, true, $context);
            } elseif ($denormalize) {
                $php .= $this->line('if (!('.$this->generateCollectionCondition($node->getType(), '$data').')'.('splitDict' === $splitMethod ? ' && [] !== $data' : '').') {', $context)
                    .$this->line('    '.$this->generateUnexpectedValueThrow($node, '$data').';', $context)
                    .$this->line('}', $context);
            } else {
                $php .= $this->generateTypeGuard($node, false, $context);
            }

            $generateItem = fn (DataModelNodeInterface $n, bool $readAtOnce): string => match (true) {
                $this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections) => $this->generateFloatCast($n, match (true) {
                    $decodeItems => $this->generateValueFormat($n, '$v'),
                    $decodeFromStream => $this->generateValueFormat($n, '\\'.Decoder::class.'::decodeStream($stream, $v[0], $v[1])'),
                    $denormalize => $this->generateCheckedScalarValue($n, '$v'),
                    default => $this->generateValueFormat($n, '$v'),
                }),
                $decodeFromStream => ($readAtOnce ? '$readers['.var_export($n->getIdentifier(), true).']' : $this->providerAccessor($n, $context)).'($stream, $v[0], $v[1]'.$this->generateNestedArguments($cyclic, $n, $context).')',
                default => $this->providerAccessor($n, $context).'($v)',
            };

            $itemPhp = $generateItem($itemNode, $readAtOnce[0] ?? false);
            $cases = '';

            foreach (array_keys($shapeNodes) as $i => $key) {
                // a scalar that doesn't have the type of its key is read with the item node, which checks it
                $shapeItemPhp = $this->canBeDecodedWithJsonDecode($shapeNodes[$key], $keepDecodedCollections) && !$this->canBeDecodedWithJsonDecode($itemNode, $keepDecodedCollections)
                    ? $this->generateCheckedShapeValue($shapeNodes[$key], $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $v[0], $v[1])' : '$v', $denormalize, $itemPhp)
                    : $generateItem($shapeNodes[$key], $readAtOnce[1 + $i] ?? false);

                if ($itemPhp !== $shapeItemPhp) {
                    $cases .= var_export((string) $key, true)." => $shapeItemPhp, ";
                }
            }

            if ($cases) {
                $itemPhp = "match ((string) \$k) { {$cases}default => $itemPhp }";
            }

            if ($node->getType()->isIdentifiedBy(TypeIdentifier::ARRAY)) {
                $php .= $this->line('$collection = [];', $context)
                    .$this->line('foreach ($data as $k => $v) {', $context)
                    .$this->line("    \$collection[\$k] = $itemPhp;", $context)
                    .$this->line('}', $context)
                    .$this->line('return $collection;', $context);
            } else {
                $arguments = $decodeFromStream ? '$stream, $data'.($cyclic ? ', $decoded' : '') : '$data';
                $php .= $this->line("\$iterable = static function ($arguments) use ($uses) {", $context)
                    .$this->line('    foreach ($data as $k => $v) {', $context)
                    .$this->line("        yield \$k => $itemPhp;", $context)
                    .$this->line('    }', $context)
                    .$this->line('};', $context)
                    .$this->line("return \$iterable($arguments);", $context);
            }

            --$context['indentation_level'];

            $php .= $this->line('};', $context);

            foreach ($itemNodes as $i => $n) {
                $itemContext = $context;
                if ($readAtOnce[$i] ?? false) {
                    $itemContext['denormalize'] = true;
                }

                if (!$this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections)) {
                    $php .= $this->generateProviders($n, $decodeFromStream && !($readAtOnce[$i] ?? false), $itemContext);
                    $context['providers'] = $itemContext['providers'];
                }

                if ($readAtOnce[$i] ?? false) {
                    $php .= $this->generateValidators($n, $context).$this->generateEagerReader($n, $context);
                }
            }

            return $php;
        }

        if ($node instanceof ObjectNode) {
            $arguments = $decodeFromStream ? '$stream, $offset, $length' : '$data';
            $cyclic = $decodeFromStream && $this->isCyclic($node, $context);

            $php = $this->line("$providerAccessor = static function ($arguments".($cyclic ? ', $nested, $decoded' : '').") use ($uses) {", $context);

            ++$context['indentation_level'];

            if ($valueObjectTransformerId = $this->getValueObjectTransformerId($node->getType()->getClassName())) {
                $data = $decodeFromStream ? '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)' : '$data';
                $php .= $this->line('$data = '.$this->generateNullGuard($node, $data).';', $context)
                    .$this->line('return $transformers->get('.var_export($valueObjectTransformerId, true).')->reverseTransform('.$this->generateCheckedScalarValue($node, '$data').', $options);', $context);

                --$context['indentation_level'];

                return $php.$this->line('};', $context);
            }

            $php .= match (true) {
                $decodeFromStream => $this->line('$data = \\'.Splitter::class.'::splitDict($stream, $offset, $length'.($cyclic ? ', $nested' : '').');', $context).$this->generateTypeGuard($node, true, $context),
                $denormalize => '',
                default => $this->generateTypeGuard($node, false, $context),
            };

            if ($decodeFromStream) {
                $php .= $this->line('return $instantiator->instantiate(\\'.$node->getType()->getClassName().'::class, static function ($object) use ($stream, $data'.($cyclic ? ', $decoded' : '').', $options, $transformers, $instantiator, &$providers) {', $context)
                    .$this->line('    $properties = [];', $context)
                    .$this->line('    foreach ($data as $k => $v) {', $context)
                    .$this->line('        match ($k) {', $context);

                foreach ($node->getProperties() as $streamedName => $property) {
                    $subject = $node->getType()->getClassName().'::$'.$property['name'];
                    $providerPhp = $this->providerAccessor($property['value'], $context).'($stream, $v[0], $v[1]'.$this->generateNestedArguments($cyclic, $property['value'], $context).')';
                    $propertyValuePhp = match (true) {
                        $this->canBeDecodedWithJsonDecode($property['value'], $keepDecodedCollections) => $this->generateValueFormat($property['value'], $this->generateNullGuard($property['value'], '\\'.Decoder::class.'::decodeStream($stream, $v[0], $v[1])', $subject)),
                        $property['value']->getType()->isNullable() => $providerPhp,
                        default => '(\\'.Decoder::class.'::isNull($stream, $v[0]) ? '.$this->generateUnexpectedNullThrow($subject).' : '.$providerPhp.')',
                    };

                    // numeric streamed names are int array keys, while split dict keys are strings
                    $php .= $this->line('            '.var_export((string) $streamedName, true).' => $properties['.var_export($property['name'], true).'] = '.$property['accessor']($propertyValuePhp).',', $context);
                }

                $php .= $this->line('            default => \\'.Decoder::class.'::validateStream($stream, $v[0], $v[1]),', $context)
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
                if ($denormalize) {
                    $php .= $this->line('if (!$data instanceof \\stdClass && [] !== $data) {', $context)
                        .$this->line('    '.$this->generateUnexpectedValueThrow($node, '$data').';', $context)
                        .$this->line('}', $context)
                        .$this->line('$data = (array) $data;', $context);
                }

                $php .= $this->line($denormalize ? '$object = (new \\ReflectionClass(\\'.$node->getType()->getClassName().'::class))->newInstanceWithoutConstructor();' : '$object = new \\'.$node->getType()->getClassName().'();', $context);

                foreach ($node->getProperties() as $streamedName => $property) {
                    $quotedStreamedName = var_export($streamedName, true);
                    $valuePhp = $this->generateNullGuard($property['value'], "\$data[$quotedStreamedName]", $node->getType()->getClassName().'::$'.$property['name']);
                    $propertyValuePhp = match (true) {
                        !$this->canBeDecodedWithJsonDecode($property['value'], $keepDecodedCollections) => $this->providerAccessor($property['value'], $context)."($valuePhp)",
                        $denormalize => $this->generateCheckedScalarValue($property['value'], $valuePhp),
                        default => $valuePhp,
                    };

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
                if (!$this->canBeDecodedWithJsonDecode($property['value'], $keepDecodedCollections)) {
                    $php .= $this->generateProviders($property['value'], $decodeFromStream, $context);
                }
            }

            return $php;
        }

        throw new LogicException(\sprintf('Unexpected "%s" data model node.', $node::class));
    }

    /**
     * Generates the branches of a composite provider for a JSON collection that was described by a split and decoded already.
     *
     * Decoding the collection again would read all its nested collections again at each level.
     * Instead, the conditions are evaluated on a small array that is a list only when "json_decode" would return a list. When the union also has another collection, the array is a list only for JSON arrays.
     *
     * @param list<string>         $conditions
     * @param array<string, mixed> $context
     */
    private function generateDescribedCollectionBranches(CompositeNode $node, array $conditions, array $context): string
    {
        $hasList = false;
        foreach ($node->getNodes() as $n) {
            $hasList = $hasList || ($n->getType() instanceof CollectionType && $n->getType()->isList());
        }

        $isList = '\'[\' === stream_get_contents($stream, 1, $offset)';
        if (!$this->hasListAndOtherCollection($node)) {
            $isList .= ' || \\'.Splitter::class.'::hasListKeys($stream, $offset, $length, $nested)';
        }

        $php = $this->line('if ($nested && $decoded) {', $context)
            .$this->line('    $data = '.($hasList ? $isList.' ? [] : [1 => 1]' : '[]').';', $context);

        foreach ($node->getNodes() as $i => $n) {
            $value = $this->canBeDecodedWithJsonDecode($n, false)
                ? $this->generateValueFormat($n, '\\'.Decoder::class.'::decodeStream($stream, $offset, $length)')
                : $this->providerAccessor($n, $context).'($stream, $offset, $length'.($this->isCyclic($n, $context) ? ', $nested, true' : '').')';

            $php .= $this->line('    if ('.$conditions[$i].') {', $context)
                .$this->line("        return $value;", $context)
                .$this->line('    }', $context);
        }

        return $php
            .$this->line('    '.$this->generateUnexpectedValueThrow($node, '$data').';', $context)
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
     * Generates the arguments that pass the description of a nested collection to the stream provider or the reader of a cyclic node.
     *
     * @param array<string, mixed> $context
     */
    private function generateNestedArguments(bool $cyclicParent, DataModelNodeInterface $child, array $context): string
    {
        if (!$this->isCyclic($child, $context)) {
            return '';
        }

        return $cyclicParent ? ', $v[2], $decoded' : ', [], false';
    }

    /**
     * Tells if the stream provider of the node can be called again while reading the value it is called for.
     *
     * The stream providers of cyclic nodes track the collections nested in what they split.
     * When a cyclic provider splits a nested value in turn, it skips the collections that were read already.
     * Cyclic providers also pass on whether the value was decoded already, as decoding validated the whole value.
     *
     * @param array<string, mixed> $context
     */
    private function isCyclic(DataModelNodeInterface $node, array $context): bool
    {
        return isset($context['cyclic_nodes'][$node->getIdentifier()]);
    }

    /**
     * @param array<string, ObjectNode> $objectNodes
     *
     * @return array<string, true>
     */
    private function collectCyclicNodes(DataModelNodeInterface $dataModel, array $objectNodes): array
    {
        $nodes = [];
        $pending = [$dataModel];

        while ($node = array_pop($pending)) {
            if (!isset($nodes[$node->getIdentifier()])) {
                $nodes[$node->getIdentifier()] = $node;
                array_push($pending, ...$this->getStreamChildNodes($node, $objectNodes));
            }
        }

        $cyclicNodes = [];

        foreach ($nodes as $identifier => $node) {
            $visited = [];
            $pending = $this->getStreamChildNodes($node, $objectNodes);

            while ($child = array_pop($pending)) {
                if ($identifier === $childIdentifier = $child->getIdentifier()) {
                    $cyclicNodes[$identifier] = true;

                    break;
                }

                if (!isset($visited[$childIdentifier])) {
                    $visited[$childIdentifier] = true;
                    array_push($pending, ...$this->getStreamChildNodes($child, $objectNodes));
                }
            }
        }

        return $cyclicNodes;
    }

    /**
     * Returns the nodes whose stream providers are called by the stream provider of the given node.
     *
     * @param array<string, ObjectNode> $objectNodes
     *
     * @return list<DataModelNodeInterface>
     */
    private function getStreamChildNodes(DataModelNodeInterface $node, array $objectNodes): array
    {
        if ($node instanceof CompositeNode) {
            return $node->getNodes();
        }

        if ($node instanceof CollectionNode) {
            // items that are read at once fall back to their stream provider when they cannot be decoded
            return [$node->getItemNode(), ...array_values($node->getShapeNodes())];
        }

        if ($node instanceof ObjectNode && !$this->getValueObjectTransformerId($node->getType()->getClassName())) {
            return array_column(($objectNodes[$node->getIdentifier()] ?? $node)->getProperties(), 'value');
        }

        return [];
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

    private function generateCheckedScalarValue(DataModelNodeInterface $node, string $accessor): string
    {
        return "(null === $accessor || \\is_scalar($accessor) ? ".$this->generateValueFormat($node, $accessor).' : '.$this->generateUnexpectedValueThrow($node, $accessor).')';
    }

    /**
     * Generates the reading of a value of an array shape that is used as decoded, or "$fallback" when it doesn't have the type of its key.
     */
    private function generateCheckedShapeValue(DataModelNodeInterface $node, string $accessor, bool $denormalize, string $fallback): string
    {
        $conditions = \array_map(fn (DataModelNodeInterface $n): string => $this->generateCompositeNodeItemCondition($n, '$value', $denormalize), $node instanceof CompositeNode ? $node->getNodes() : [$node]);
        $value = '$value';

        // JSON integers are decoded as int
        if ($this->needsFloatCast($node)) {
            $conditions[] = '\\is_int($value)';
            $value = '(\\is_int($value) ? (float) $value : $value)';
        }

        // the first condition assigns the value, so that the accessor is evaluated once
        $condition = implode(' || ', $conditions);
        $condition = substr_replace($condition, "(\$value = $accessor)", strpos($condition, '$value'), \strlen('$value'));

        return "($condition ? $value : $fallback)";
    }

    private function generateUnexpectedValueThrow(DataModelNodeInterface $node, string $accessor): string
    {
        return 'throw new \\'.UnexpectedValueException::class."(\\sprintf('Unexpected \"%s\" value for \"%s\".', \\get_debug_type($accessor), ".var_export($node->getIdentifier(), true).'))';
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
        return $this->line('if ('.($decodeFromStream ? 'null === $data' : '!\\is_array($data)').') {', $context)
            .$this->line('    '.$this->generateUnexpectedValueThrow($node, '$data').';', $context)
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

    private function generateCompositeNodeItemCondition(DataModelNodeInterface $node, string $accessor, bool $denormalize): string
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
            if ($denormalize) {
                return $this->generateCollectionCondition($type, $accessor);
            }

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
            return $denormalize ? "$accessor instanceof \\stdClass" : "\\is_array($accessor)";
        }

        if ($type instanceof BuiltinType) {
            return '\\is_'.$type->getTypeIdentifier()->value."($accessor)";
        }

        throw new LogicException(\sprintf('Unexpected "%s" type.', $type::class));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function providerAccessor(DataModelNodeInterface $node, array $context): string
    {
        return (($context['denormalize'] ?? false) ? '$denormalizers' : '$providers').'['.var_export($node->getIdentifier(), true).']';
    }

    private function generateCollectionCondition(CollectionType $type, string $accessor): string
    {
        $keyType = $type->getCollectionKeyType();

        return match (true) {
            $type->isList() => "\\is_array($accessor)",
            $keyType instanceof BuiltinType && TypeIdentifier::STRING === $keyType->getTypeIdentifier() => "$accessor instanceof \\stdClass",
            default => "\\is_array($accessor) || $accessor instanceof \\stdClass",
        };
    }

    /**
     * @param array<string, mixed> $context
     */
    private function generateEagerReader(DataModelNodeInterface $node, array &$context): string
    {
        $identifier = var_export($node->getIdentifier(), true);
        if (isset($context['readers'][$node->getIdentifier()])) {
            return '';
        }
        $context['readers'][$node->getIdentifier()] = true;
        $php = $this->line('$readers['.$identifier.'] = static function ($stream, $offset, $length'.($this->isCyclic($node, $context) ? ', $nested, $decoded' : '').') use (&$providers, &$denormalizers, &$validators) {', $context)
            .$this->line('    $contents = \\'.Decoder::class.'::readStream($stream, $offset, $length);', $context)
            .$this->line('    try {', $context)
            .$this->line('        $data = \\'.Decoder::class.'::decodeContents($contents, false);', $context)
            .$this->line('    } catch (\\'.InvalidStreamException::class.' $e) {', $context)
            .$this->line('        if (\\JSON_ERROR_INVALID_PROPERTY_NAME !== $e->getPrevious()?->getCode()) {', $context)
            .$this->line('            throw $e;', $context)
            .$this->line('        }', $context)
            .$this->line('        return $providers['.$identifier.']($stream, $offset, $length'.($this->isCyclic($node, $context) ? ', $nested, $decoded' : '').');', $context)
            .$this->line('    }', $context)
            // duplicated keys are tolerated inside the values of unmapped keys, so the validators decide
            .$this->line('    if (\\'.Decoder::class.'::hasDuplicateKeys($contents, $data)) {', $context)
            .$this->line('        $validators['.$identifier.']($stream, $offset, $length, $data, []);', $context)
            .$this->line('    }', $context)
            .$this->line('    return $denormalizers['.$identifier.']($data);', $context)
            .$this->line('};', $context);

        return $php.$this->generateProviders($node, true, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function generateValidators(DataModelNodeInterface $node, array &$context): string
    {
        if ($node instanceof ObjectNode && $node->isMock()) {
            $node = $context['object_nodes'][$node->getIdentifier()];
        }

        if (!$this->isStructured($node) || isset($context['validators'][$node->getIdentifier()])) {
            return '';
        }
        $context['validators'][$node->getIdentifier()] = true;
        $accessor = '$validators['.var_export($node->getIdentifier(), true).']';
        // $nested is what splitting the parent value returned about the value, so that splitting the value skips the nested collections read already
        $php = $this->line("$accessor = static function (\$stream, \$offset, \$length, \$data, \$nested) use (&\$validators) {", $context);
        ++$context['indentation_level'];
        $children = [];

        // for a duplicated key, $data is the last value while the splits read the first value, which can be null
        // the split then returns null, and the split of the parent value rejects the key just after
        if ($node instanceof CompositeNode) {
            // unstructured nodes hold no keys, and as structured nodes conditions may overlap, the first match wins
            foreach ($node->getNodes() as $child) {
                if (!$this->isStructured($child)) {
                    continue;
                }

                $php .= $this->line('if ('.$this->generateCompositeNodeItemCondition($child, '$data', true).') {', $context)
                    .$this->line('    $validators['.var_export($child->getIdentifier(), true).']($stream, $offset, $length, $data, $nested);', $context)
                    .$this->line('    return;', $context)
                    .$this->line('}', $context);
                $children[] = $child;
            }
        } elseif ($node instanceof CollectionNode) {
            $keyType = $node->getType()->getCollectionKeyType();
            $splitMethod = match (true) {
                $node->getType()->isList() => 'splitList',
                $keyType instanceof BuiltinType && TypeIdentifier::STRING === $keyType->getTypeIdentifier() => 'splitDict',
                default => 'splitCollection',
            };
            $php .= $this->line('if ('.$this->generateCollectionCondition($node->getType(), '$data').') {', $context)
                .$this->line('    foreach (\\'.Splitter::class.'::'.$splitMethod.'($stream, $offset, $length, $nested) ?? [] as $k => $v) {', $context);
            $child = $node->getItemNode();
            if ($this->isStructured($child)) {
                // json_decode() keeps the last value of a duplicated key, so the keys of the first value can be missing
                $php .= $this->line('        $validators['.var_export($child->getIdentifier(), true).']($stream, $v[0], $v[1], \\is_array($data) ? ($data[$k] ?? null) : ($data->{$k} ?? null), $v[2]);', $context);
            }
            $php .= $this->line('    }', $context).$this->line('}', $context);
            $children[] = $child;
        } elseif ($node instanceof ObjectNode) {
            $php .= $this->line('if ($data instanceof \\stdClass) {', $context)
                .$this->line('    foreach (\\'.Splitter::class.'::splitDict($stream, $offset, $length, $nested) ?? [] as $k => $v) {', $context);
            $structured = [];
            foreach ($node->getProperties() as $name => $property) {
                if ($this->isStructured($property['value'])) {
                    $structured[$name] = $property['value'];
                }
            }
            if ($structured) {
                $php .= $this->line('        match ($k) {', $context);
                foreach ($structured as $name => $child) {
                    $php .= $this->line('            '.var_export((string) $name, true).' => $validators['.var_export($child->getIdentifier(), true).']($stream, $v[0], $v[1], $data->{$k} ?? null, $v[2]),', $context);
                    $children[] = $child;
                }
                $php .= $this->line('            default => null,', $context).$this->line('        };', $context);
            }
            $php .= $this->line('    }', $context).$this->line('}', $context);
        }

        --$context['indentation_level'];
        $php .= $this->line('};', $context);
        foreach ($children as $child) {
            $php .= $this->generateValidators($child, $context);
        }

        return $php;
    }

    /**
     * @param array<string, ObjectNode> $nodes
     *
     * @return array<string, ObjectNode>
     */
    private function collectObjectNodes(DataModelNodeInterface $node, array &$nodes = []): array
    {
        if ($node instanceof CollectionNode) {
            foreach ([$node->getItemNode(), ...array_values($node->getShapeNodes())] as $n) {
                $this->collectObjectNodes($n, $nodes);
            }

            return $nodes;
        }

        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                $this->collectObjectNodes($n, $nodes);
            }

            return $nodes;
        }

        if (!$node instanceof ObjectNode || $node->isMock() || isset($nodes[$node->getIdentifier()])) {
            return $nodes;
        }

        $nodes[$node->getIdentifier()] = $node;
        foreach ($node->getProperties() as $property) {
            $this->collectObjectNodes($property['value'], $nodes);
        }

        return $nodes;
    }

    private function isStructured(DataModelNodeInterface $node): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if ($this->isStructured($n)) {
                    return true;
                }
            }

            return false;
        }

        return $node instanceof CollectionNode || ($node instanceof ObjectNode && !$this->getValueObjectTransformerId($node->getType()->getClassName()));
    }

    /**
     * @param array<string, ObjectNode> $objectNodes
     * @param array<string, true>       $visited
     */
    private function canBeReadAtOnce(DataModelNodeInterface $node, array $objectNodes, array &$visited = []): bool
    {
        if ($node instanceof CollectionNode) {
            return $node->getType()->isIdentifiedBy(TypeIdentifier::ARRAY) && $this->canBeReadAtOnce($node->getItemNode(), $objectNodes, $visited);
        }

        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if (!$this->canBeReadAtOnce($n, $objectNodes, $visited)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof ScalarNode) {
            return !$node->getType()->isIdentifiedBy(TypeIdentifier::MIXED, TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE, TypeIdentifier::OBJECT);
        }

        if (!$node instanceof ObjectNode || isset($visited[$node->getIdentifier()]) || $this->getValueObjectTransformerId($node->getType()->getClassName())) {
            return true;
        }

        $visited[$node->getIdentifier()] = true;
        foreach (($objectNodes[$node->getIdentifier()] ?? $node)->getProperties() as $property) {
            if (!$this->canBeReadAtOnce($property['value'], $objectNodes, $visited)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determines if the $node can be decoded using a simple "json_decode".
     */
    private function canBeDecodedWithJsonDecode(DataModelNodeInterface $node, bool $keepDecodedCollections): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if (!$this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof CollectionNode) {
            // json_decode() returns arrays, while collection objects are read as generators
            return $keepDecodedCollections && !$node->getType()->isIdentifiedBy(TypeIdentifier::OBJECT)
                && array_all([$node->getItemNode(), ...$node->getShapeNodes()], fn (DataModelNodeInterface $n): bool => !$this->needsFloatCast($n) && $this->canBeDecodedWithJsonDecode($n, $keepDecodedCollections));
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
