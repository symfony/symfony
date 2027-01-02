<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Write;

use Psr\Container\ContainerInterface;
use Symfony\Component\JsonStreamer\DataModel\Write\BackedEnumNode;
use Symfony\Component\JsonStreamer\DataModel\Write\CollectionNode;
use Symfony\Component\JsonStreamer\DataModel\Write\CompositeNode;
use Symfony\Component\JsonStreamer\DataModel\Write\DataModelNodeInterface;
use Symfony\Component\JsonStreamer\DataModel\Write\ObjectNode;
use Symfony\Component\JsonStreamer\DataModel\Write\ScalarNode;
use Symfony\Component\JsonStreamer\Exception\LogicException;
use Symfony\Component\JsonStreamer\Exception\NotEncodableValueException;
use Symfony\Component\JsonStreamer\Exception\RuntimeException;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\PhpGeneratorTrait;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\WrappingTypeInterface;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Generates PHP code that writes data to JSON stream.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class PhpGenerator
{
    use PhpGeneratorTrait;

    private const JSON_ENCODE_FLAGS = \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;
    private const THROWING_JSON_ENCODE_FLAGS_EXPRESSION = '\\JSON_THROW_ON_ERROR | \\JSON_PRESERVE_ZERO_FRACTION | \\JSON_UNESCAPED_SLASHES | \\JSON_UNESCAPED_UNICODE';
    private const MAX_DEPTH = 512;
    private const BUFFER_SIZE = 8192;

    private string $pendingString = '';

    /**
     * @var list<string>
     */
    private array $pendingExpressions = [];

    private bool $isBufferDefined = true;

    public function __construct(
        private ContainerInterface $transformers,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    public function generate(DataModelNodeInterface $dataModel, array $options = [], array $context = []): string
    {
        $context['depth'] = 0;
        $context['indentation_level'] = 1;

        $this->pendingString = '';
        $this->pendingExpressions = [];
        $this->isBufferDefined = true;

        $generators = $this->generateObjectGenerators($dataModel, $options, $context);

        // filter generators to mock only
        $generators = array_intersect_key($generators, $context['mocks'] ?? []);
        $context['generated_generators'] = array_intersect_key($context['generated_generators'] ?? [], $context['mocks'] ?? []);

        $this->isBufferDefined = false;

        $context['indentation_level'] = 2;
        $yields = $this->generateYields($dataModel, $options, $context)
            .$this->yieldBuffer($context);

        $context['indentation_level'] = 0;
        $docType = str_replace('*/', '*\/', (string) $dataModel->getType());
        $exceptionMessagePrefix = var_export('Cannot encode "'.(string) $dataModel->getType().'" to JSON: ', true);

        return $this->line('<?php', $context)
            .$this->line('', $context)
            .$this->line('/**', $context)
            .$this->line(' * @param '.$docType.' $data', $context)
            .$this->line(' */', $context)
            .$this->line('return static function (mixed $data, \\'.ContainerInterface::class.' $transformers, array $options): \\Traversable {', $context)
            .implode('', $generators)
            .$this->line('    try {', $context)
            .$yields
            .$this->line('    } catch (\\JsonException $e) {', $context)
            .$this->line('        throw new \\'.NotEncodableValueException::class.'('.$exceptionMessagePrefix.'.$e->getMessage(), 0, $e);', $context)
            .$this->line('    }', $context)
            .$this->line('};', $context);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     *
     * @return array<string, string>
     */
    private function generateObjectGenerators(DataModelNodeInterface $node, array $options, array &$context): array
    {
        if ($node instanceof ObjectNode && $node->isMock()) {
            $context['mocks'][$node->getIdentifier()] = true;

            return [];
        }

        if ($context['generated_generators'][$node->getIdentifier()] ?? false) {
            return [];
        }

        if ($node instanceof CollectionNode) {
            $generators = $this->generateObjectGenerators($node->getItemNode(), $options, $context);
            foreach ($node->getShapeNodes() as $n) {
                $generators = [...$generators, ...$this->generateObjectGenerators($n, $options, $context)];
            }

            return $generators;
        }

        if ($node instanceof CompositeNode) {
            $generators = [];
            foreach ($node->getNodes() as $n) {
                $generators = [
                    ...$generators,
                    ...$this->generateObjectGenerators($n, $options, $context),
                ];
            }

            return $generators;
        }

        if ($node instanceof ObjectNode) {
            if ($this->getValueObjectTransformerId($node->getType()->getClassName())) {
                return [];
            }

            $context['generating_generator'] = true;

            ++$context['indentation_level'];
            $yields = $this->generateYields($node->withAccessor('$data'), $options, $context)
                .$this->yieldBuffer($context, true);
            --$context['indentation_level'];

            $generators = [
                $node->getIdentifier() => $this->line('$generators['.var_export($node->getIdentifier(), true).'] = static function ($data, $depth, &$buffer) use ($transformers, $options, &$generators) {', $context)
                    .$yields
                    .$this->line('};', $context),
            ];

            foreach ($node->getProperties() as $n) {
                $generators = [
                    ...$generators,
                    ...$this->generateObjectGenerators($n, $options, $context),
                ];
            }

            unset($context['generating_generator']);
            $context['generated_generators'][$node->getIdentifier()] = true;

            return $generators;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    private function generateYields(DataModelNodeInterface $dataModelNode, array $options, array $context): string
    {
        $accessor = $dataModelNode->getAccessor();

        // collections in a union cannot be told apart at runtime, so they are encoded as is
        $castToObject = !($context['union_of_collections'] ?? false) && $this->shouldCastToObject($dataModelNode);
        $isCheckedList = $context['is_checked_list'] ?? false;
        unset($context['union_of_collections'], $context['is_checked_list']);

        if ($dataModelNode instanceof ScalarNode && $dataModelNode->getType()->isIdentifiedBy(TypeIdentifier::INT)) {
            if ($context['is_checked_scalar'] ?? false) {
                return $this->append("(string) $accessor", $context);
            }

            return $this->append("(\\is_int(\$intValue = $accessor) ? (string) \$intValue : ".$this->encode('$intValue', $context).')', $context);
        }

        if ($this->canBeEncodedWithJsonEncode($dataModelNode)) {
            return $this->appendEncoded($castToObject ? "\\array_is_list(\$dict = $accessor) ? (object) \$dict : \$dict" : $accessor, $context, $this->shouldForceObject($dataModelNode), !$this->isPlainScalar($dataModelNode));
        }

        if ($context['depth'] >= self::MAX_DEPTH) {
            return $this->line('throw new '.NotEncodableValueException::class.'(\'Maximum stack depth exceeded\');', $context);
        }

        if ($dataModelNode instanceof ScalarNode) {
            return match (true) {
                TypeIdentifier::NULL === $dataModelNode->getType()->getTypeIdentifier() => $this->appendString('null', $context),
                TypeIdentifier::BOOL === $dataModelNode->getType()->getTypeIdentifier() => $this->append("($accessor ? 'true' : 'false')", $context),
                default => $this->append($this->encode($accessor, $context), $context),
            };
        }

        if ($dataModelNode instanceof BackedEnumNode) {
            return $this->append($this->encode("{$accessor}->value", $context), $context);
        }

        if ($dataModelNode instanceof CompositeNode) {
            $isUnionOfCollections = $this->isUnionOfCollections($dataModelNode);
            $nodes = $dataModelNode->getNodes();

            // int-keyed arrays are told apart from the other collections by being lists, so they are checked first
            $checkLists = $isUnionOfCollections && array_filter($nodes, fn (DataModelNodeInterface $n): bool => $n instanceof CollectionNode && !$this->isList($n));
            if ($checkLists) {
                usort($nodes, fn (DataModelNodeInterface $a, DataModelNodeInterface $b): int => $this->isIntKeyedArray($b) <=> $this->isIntKeyedArray($a));
            }

            $php = $this->flushBuffer($context);
            foreach ($nodes as $i => $node) {
                $condition = $this->generateCompositeNodeItemCondition($node);
                if ($checkList = $checkLists && $this->isIntKeyedArray($node)) {
                    $condition .= " && \\array_is_list({$node->getAccessor()})";
                }

                $php .= $this->line((0 === $i ? 'if' : '} elseif').' ('.$condition.') {', $context);

                ++$context['indentation_level'];
                $php .= $this->generateYields($node, $options, [
                    'union_of_collections' => $isUnionOfCollections,
                    'is_checked_list' => $checkList,
                    'is_checked_scalar' => $node instanceof ScalarNode,
                ] + $context)
                    .$this->flushBuffer($context);
                --$context['indentation_level'];
            }

            return $php
                .$this->line('} else {', $context)
                .$this->line('    throw new \\'.UnexpectedValueException::class."(\\sprintf('Unexpected \"%s\" value.', \get_debug_type($accessor)));", $context)
                .$this->line('}', $context);
        }

        if ($dataModelNode instanceof CollectionNode) {
            if ($dataModelNode->getType()->isIdentifiedBy(TypeIdentifier::ITERABLE) && $this->canItemsBeEncodedWithJsonEncode($dataModelNode)) {
                $php = $this->flushBuffer($context)
                    .$this->line("if (\is_array($accessor)) {", $context);

                ++$context['indentation_level'];
                $php .= $this->appendEncoded($castToObject ? "\\array_is_list(\$dict = $accessor) ? (object) \$dict : \$dict" : $accessor, $context, $this->shouldForceObject($dataModelNode), true)
                    .$this->flushBuffer($context);
                --$context['indentation_level'];

                $php .= $this->line('} else {', $context);

                ++$context['indentation_level'];
                $php .= $this->generateCollectionLoop($dataModelNode, $options, $context)
                    .$this->flushBuffer($context);
                --$context['indentation_level'];

                return $php
                    .$this->line('}', $context);
            }

            if (!$this->isList($dataModelNode) && !$this->isDict($dataModelNode) && $this->canItemsBeEncodedWithJsonEncode($dataModelNode, 0, false)) {
                // write lists as JSON arrays, like json_encode() does for "int|string" keys
                $collection = '$collection'.($context['depth'] + 1);
                $php = $this->flushBuffer($context)
                    .$this->line("if (\\is_array($collection = $accessor) && \\array_is_list($collection)) {", $context);

                ++$context['indentation_level'];
                $php .= $this->generateCollectionLoop(new CollectionNode($collection, Type::list($dataModelNode->getType()->getCollectionValueType()), $dataModelNode->getItemNode(), $dataModelNode->getKeyNode(), $dataModelNode->getShapeNodes()), $options, $context)
                    .$this->flushBuffer($context);
                --$context['indentation_level'];

                $php .= $this->line('} else {', $context);

                ++$context['indentation_level'];
                $php .= $this->generateCollectionLoop($dataModelNode->withAccessor($collection), $options, $context)
                    .$this->flushBuffer($context);
                --$context['indentation_level'];

                return $php
                    .$this->line('}', $context);
            }

            if ($this->isList($dataModelNode) && !$dataModelNode->getType()->isList() && !$isCheckedList) {
                // keep int keys that are not a list, like json_encode() does
                $collection = '$collection'.($context['depth'] + 1);

                return $this->generateCollectionLoop($dataModelNode->withAccessor($collection), $options, $context, "!\\is_array($collection = $accessor) || \\array_is_list($collection)");
            }

            return $this->generateCollectionLoop($dataModelNode, $options, $context);
        }

        if ($dataModelNode instanceof ObjectNode) {
            if ($valueObjectTransformerId = $this->getValueObjectTransformerId($dataModelNode->getType()->getClassName())) {
                $rawValue = '$transformers->get('.var_export($valueObjectTransformerId, true).")->transform({$dataModelNode->getAccessor()}, \$options)";

                return $this->append($this->encode($rawValue, $context), $context);
            }

            if (isset($context['generated_generators'][$dataModelNode->getIdentifier()]) || $dataModelNode->isMock()) {
                return $this->flushBuffer($context)
                    .$this->line('yield from $generators['.var_export($dataModelNode->getIdentifier(), true).']('.$accessor.', '.$this->depthExpression($context).', $buffer);', $context);
            }

            $php = $this->generateRuntimeDepthCheck($context);

            ++$context['depth'];

            $prefixVariable = '$prefix'.$context['depth'];

            // the separator is only resolved at runtime while every written property may be null
            $staticPrefix = '';

            $php .= $this->appendString('{', $context);

            foreach ($dataModelNode->getProperties() as $name => $propertyNode) {
                // numeric streamed names are int array keys
                $encodedName = json_encode((string) $name, self::JSON_ENCODE_FLAGS);
                if (false === $encodedName) {
                    throw new RuntimeException(\sprintf('Cannot encode "%s"', $name));
                }

                $encodedName = substr($encodedName, 1, -1);

                // the accessor can be a hook or a value transformer call, so it must be evaluated once
                if ($this->readsAccessorSeveralTimes($propertyNode, $context)) {
                    $property = '$property'.$context['depth'];
                    $php .= $this->flushBuffer($context)
                        .$this->line("$property = {$propertyNode->getAccessor()};", $context);
                    $propertyNode = $propertyNode->withAccessor($property);
                }

                if ($propertyNode instanceof CompositeNode && $propertyNode->getType() instanceof NullableType) {
                    $nonNullableCompositeParts = array_values(array_filter(
                        $propertyNode->getNodes(),
                        static fn (DataModelNodeInterface $n): bool => !($n instanceof ScalarNode && $n->getType()->isIdentifiedBy(TypeIdentifier::NULL)),
                    ));

                    $propertyNode = 1 === \count($nonNullableCompositeParts)
                        ? $nonNullableCompositeParts[0]
                        : new CompositeNode($propertyNode->getAccessor(), $nonNullableCompositeParts);

                    $php .= $this->flushBuffer($context);

                    if ('' === $staticPrefix) {
                        $php .= $this->line($prefixVariable.' = \'\';', $context);
                        $staticPrefix = null;
                    }

                    $prefix = $staticPrefix ?? '{'.$prefixVariable.'}';
                    $updatePrefix = null === $staticPrefix && $name !== array_key_last($dataModelNode->getProperties());

                    $php .= $this->line('if (null === '.$propertyNode->getAccessor().' && ($options[\'include_null_properties\'] ?? false)) {', $context);

                    ++$context['indentation_level'];

                    $php .= $this->appendString($prefix, $context, false)
                        .$this->appendString('"'.$encodedName.'":', $context)
                        .$this->appendString('null', $context)
                        .$this->flushBuffer($context)
                        .($updatePrefix ? $this->line($prefixVariable.' = \',\';', $context) : '');

                    --$context['indentation_level'];

                    $php .= $this->line('}', $context)
                        .$this->line('if (null !== '.$propertyNode->getAccessor().') {', $context);

                    ++$context['indentation_level'];

                    $php .= $this->appendString($prefix, $context, false)
                        .$this->appendString('"'.$encodedName.'":', $context)
                        .$this->generateYields($propertyNode, $options, $context)
                        .$this->flushBuffer($context)
                        .($updatePrefix ? $this->line($prefixVariable.' = \',\';', $context) : '');

                    --$context['indentation_level'];

                    $php .= $this->line('}', $context);
                } else {
                    $php .= $this->appendString($staticPrefix ?? '{'.$prefixVariable.'}', $context, false)
                        .$this->appendString('"'.$encodedName.'":', $context)
                        .$this->generateYields($propertyNode, $options, $context);

                    $staticPrefix = ',';
                }
            }

            return $php
                .$this->appendString('}', $context);
        }

        throw new LogicException(\sprintf('Unexpected "%s" node', $dataModelNode::class));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function encode(string $value, array $context, bool $forceObject = false, ?string $maxDepth = null): string
    {
        $maxDepth ??= (string) (self::MAX_DEPTH - $context['depth']);

        return "\json_encode($value, ".self::THROWING_JSON_ENCODE_FLAGS_EXPRESSION.($forceObject ? ' | \\JSON_FORCE_OBJECT' : '').", $maxDepth)";
    }

    /**
     * @param array<string, mixed> $context
     */
    private function appendEncoded(string $value, array $context, bool $forceObject, bool $mayBeContainer): string
    {
        if (!$mayBeContainer || !($context['generating_generator'] ?? false)) {
            return $this->append($this->encode($value, $context, $forceObject), $context);
        }

        $maxDepth = self::MAX_DEPTH - $context['depth'];

        return $this->line('$encoded = '.$this->encode($value, $context, $forceObject, "\\max(1, $maxDepth - \$depth)").';', $context)
            .$this->generateMaxDepthCheck("\$depth >= $maxDepth && ('[' === \$encoded[0] || '{' === \$encoded[0])", $context)
            .$this->append('$encoded', $context)
            .$this->flushBuffer($context)
            .$this->line('unset($encoded);', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function generateRuntimeDepthCheck(array $context): string
    {
        if (!($context['generating_generator'] ?? false)) {
            return '';
        }

        return $this->generateMaxDepthCheck($this->depthExpression($context).' >= '.self::MAX_DEPTH, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function generateMaxDepthCheck(string $condition, array $context): string
    {
        return $this->line("if ($condition) {", $context)
            .$this->line('    throw new \\'.NotEncodableValueException::class.'(\'Maximum stack depth exceeded\');', $context)
            .$this->line('}', $context);
    }

    /**
     * Object generators receive the depth at which they are called, the context depth being relative to it.
     *
     * @param array<string, mixed> $context
     */
    private function depthExpression(array $context): string
    {
        if (!($context['generating_generator'] ?? false)) {
            return (string) $context['depth'];
        }

        return 0 === $context['depth'] ? '$depth' : '$depth + '.$context['depth'];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function append(string $expression, array $context): string
    {
        $this->closePendingString();
        $this->pendingExpressions[] = $expression;

        return '';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function appendString(string $string, array $context, bool $escapeDollar = true): string
    {
        $this->pendingString .= addcslashes($string, "\\\"\n\r\t\v\e\f".($escapeDollar ? '$' : ''));

        return '';
    }

    /**
     * @param array<string, mixed> $context
     */
    private function flushBuffer(array $context): string
    {
        $expression = $this->takePendingExpression();

        if ($this->isBufferDefined) {
            return null !== $expression ? $this->line("\$buffer .= $expression;", $context) : '';
        }

        $this->isBufferDefined = true;

        return $this->line('$buffer = '.($expression ?? '\'\'').';', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function yieldBuffer(array $context, bool $whenFull = false): string
    {
        if (!$whenFull && !$this->isBufferDefined) {
            $expression = $this->takePendingExpression();

            return null !== $expression ? $this->line("yield $expression;", $context) : '';
        }

        return $this->flushBuffer($context)
            .$this->line($whenFull ? 'if (\\strlen($buffer) >= '.self::BUFFER_SIZE.') {' : 'if (\'\' !== $buffer) {', $context)
            .$this->line('    yield $buffer;', $context)
            .($whenFull ? $this->line('    $buffer = \'\';', $context) : '')
            .$this->line('}', $context);
    }

    private function closePendingString(): void
    {
        if ('' === $this->pendingString) {
            return;
        }

        $this->pendingExpressions[] = '"'.$this->pendingString.'"';
        $this->pendingString = '';
    }

    private function takePendingExpression(): ?string
    {
        $this->closePendingString();

        if ([] === $this->pendingExpressions) {
            return null;
        }

        $expression = implode('.', $this->pendingExpressions);
        $this->pendingExpressions = [];

        return $expression;
    }

    private function generateCompositeNodeItemCondition(DataModelNodeInterface $node): string
    {
        $accessor = $node->getAccessor();
        $type = $node->getType();

        if ($type->isIdentifiedBy(TypeIdentifier::NULL, TypeIdentifier::NEVER, TypeIdentifier::VOID)) {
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

        while ($type instanceof WrappingTypeInterface) {
            $type = $type->getWrappedType();
        }

        if ($type instanceof ObjectType) {
            return "$accessor instanceof \\".$type->getClassName();
        }

        if ($type instanceof BuiltinType) {
            return '\\is_'.$type->getTypeIdentifier()->value."($accessor)";
        }

        throw new LogicException(\sprintf('Unexpected "%s" type.', $type::class));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    private function generateCollectionLoop(CollectionNode $dataModelNode, array $options, array $context, ?string $isListCondition = null): string
    {
        $accessor = $dataModelNode->getAccessor();
        $keyAccessor = $dataModelNode->getKeyNode()->getAccessor();
        $php = $this->generateRuntimeDepthCheck($context);
        ++$context['depth'];

        if (null !== $isListCondition) {
            $isList = '$isList'.$context['depth'];

            $php .= $this->flushBuffer($context)
                .$this->line("$isList = $isListCondition;", $context)
                .$this->append("($isList ? '[' : '{')", $context)
                .$this->flushBuffer($context)
                .$this->line('$prefix'.$context['depth'].' = \'\';', $context)
                .$this->line("foreach ($accessor as $keyAccessor => ".$dataModelNode->getItemNode()->getAccessor().') {', $context);

            ++$context['indentation_level'];
            $php .= $this->generateShapeKey($dataModelNode, $context)
                .$this->line("$keyAccessor = $isList ? '' : '\"'.(is_int($keyAccessor) ? $keyAccessor : \\substr(\\json_encode($keyAccessor, ".self::THROWING_JSON_ENCODE_FLAGS_EXPRESSION.'), 1, -1)).\'":\';', $context)
                .$this->appendString('{$prefix'.$context['depth'].'}{'.$keyAccessor.'}', $context, false)
                .$this->generateItemYields($dataModelNode, $options, $context)
                .$this->flushBuffer($context)
                .$this->line('$prefix'.$context['depth'].' = \',\';', $context)
                .$this->yieldBuffer($context, true);
            --$context['indentation_level'];

            return $php
                .$this->line('}', $context)
                .$this->append("($isList ? ']' : '}')", $context);
        }

        if ($this->isList($dataModelNode)) {
            $php .= $this->appendString('[', $context)
                .$this->flushBuffer($context)
                .$this->line('$prefix'.$context['depth'].' = \'\';', $context)
                .$this->line("foreach ($accessor as ".($dataModelNode->getShapeNodes() ? "$keyAccessor => " : '').$dataModelNode->getItemNode()->getAccessor().') {', $context);

            ++$context['indentation_level'];
            $php .= $this->generateShapeKey($dataModelNode, $context)
                .$this->appendString('{$prefix'.$context['depth'].'}', $context, false)
                .$this->generateItemYields($dataModelNode, $options, $context)
                .$this->flushBuffer($context)
                .$this->line('$prefix'.$context['depth'].' = \',\';', $context)
                .$this->yieldBuffer($context, true);

            --$context['indentation_level'];

            return $php
                .$this->line('}', $context)
                .$this->appendString(']', $context);
        }

        $escapedKey = "$keyAccessor = is_int($keyAccessor) ? $keyAccessor : \substr(\json_encode($keyAccessor, ".self::THROWING_JSON_ENCODE_FLAGS_EXPRESSION.'), 1, -1);';

        $php .= $this->appendString('{', $context)
            .$this->flushBuffer($context)
            .$this->line('$prefix'.$context['depth'].' = \'\';', $context)
            .$this->line("foreach ($accessor as $keyAccessor => ".$dataModelNode->getItemNode()->getAccessor().') {', $context);

        ++$context['indentation_level'];
        $php .= $this->generateShapeKey($dataModelNode, $context)
            .$this->line($escapedKey, $context)
            .$this->appendString('{$prefix'.$context['depth'].'}"{'.$keyAccessor.'}":', $context, false)
            .$this->generateItemYields($dataModelNode, $options, $context)
            .$this->flushBuffer($context)
            .$this->line('$prefix'.$context['depth'].' = \',\';', $context)
            .$this->yieldBuffer($context, true);

        --$context['indentation_level'];

        return $php
            .$this->line('}', $context)
            .$this->appendString('}', $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function readsAccessorSeveralTimes(DataModelNodeInterface $node, array $context): bool
    {
        if ($node instanceof CompositeNode) {
            return true;
        }

        if ($node instanceof CollectionNode) {
            return $node->getType()->isIdentifiedBy(TypeIdentifier::ITERABLE) && $this->canItemsBeEncodedWithJsonEncode($node);
        }

        return $node instanceof ObjectNode && !$node->isMock() && !isset($context['generated_generators'][$node->getIdentifier()]);
    }

    /**
     * Keeps the key of a value of an array shape, as the one of the loop is escaped before it is written.
     *
     * @param array<string, mixed> $context
     */
    private function generateShapeKey(CollectionNode $node, array $context): string
    {
        return $node->getShapeNodes() ? $this->line('$shapeKey'.$context['depth']." = {$node->getKeyNode()->getAccessor()};", $context) : '';
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     */
    private function generateItemYields(CollectionNode $node, array $options, array $context): string
    {
        if (!$shapeNodes = $node->getShapeNodes()) {
            return $this->generateYields($node->getItemNode(), $options, $context);
        }

        $php = $this->flushBuffer($context);
        $branch = 'if';
        foreach ($shapeNodes as $key => $shapeNode) {
            // a value that doesn't have the type of its key is written with the item node, which checks it
            $condition = implode(' || ', \array_map($this->generateCompositeNodeItemCondition(...), $shapeNode instanceof CompositeNode ? $shapeNode->getNodes() : [$shapeNode]));
            $php .= $this->line("$branch (".var_export($key, true).' === $shapeKey'.$context['depth'].' && ('.$condition.')) {', $context);

            ++$context['indentation_level'];
            $php .= $this->generateYields($shapeNode, $options, $context).$this->flushBuffer($context);
            --$context['indentation_level'];

            $branch = '} elseif';
        }

        $php .= $this->line('} else {', $context);

        ++$context['indentation_level'];
        $php .= $this->generateYields($node->getItemNode(), $options, $context).$this->flushBuffer($context);
        --$context['indentation_level'];

        return $php.$this->line('}', $context);
    }

    private function isPlainScalar(DataModelNodeInterface $node): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if (!$this->isPlainScalar($n)) {
                    return false;
                }
            }

            return true;
        }

        return $node instanceof BackedEnumNode || $node instanceof ScalarNode && $node->getType()->isIdentifiedBy(TypeIdentifier::INT, TypeIdentifier::FLOAT, TypeIdentifier::STRING, TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE, TypeIdentifier::NULL);
    }

    /**
     * Determines if the $node can be encoded using a simple "json_encode".
     */
    private function canBeEncodedWithJsonEncode(DataModelNodeInterface $node, int $depth = 0, bool $splitDictLists = true): bool
    {
        if ($node instanceof CompositeNode) {
            $isUnionOfCollections = $this->isUnionOfCollections($node);

            foreach ($node->getNodes() as $n) {
                if ((!$isUnionOfCollections && $this->shouldCastToObject($n)) || !$this->canBeEncodedWithJsonEncode($n, $depth, $splitDictLists && !$isUnionOfCollections)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof CollectionNode) {
            return $node->getType()->isIdentifiedBy(TypeIdentifier::ARRAY) && $this->canItemsBeEncodedWithJsonEncode($node, $depth, $splitDictLists);
        }

        if (!$node instanceof ScalarNode) {
            // json_encode() writes what jsonSerialize() returns instead of the backing value
            return $node instanceof BackedEnumNode && !is_a($node->getType()->getClassName(), \JsonSerializable::class, true);
        }

        $type = $node->getType();

        // "null" will be written directly using the "null" string
        // "bool" will be written directly using the "true" or "false" string
        // but it must not prevent any json_encode if nested
        if ($type->isIdentifiedBy(TypeIdentifier::NULL) || $type->isIdentifiedBy(TypeIdentifier::BOOL)) {
            return $depth > 0;
        }

        return true;
    }

    private function canItemsBeEncodedWithJsonEncode(CollectionNode $node, int $depth = 0, bool $splitDictLists = true): bool
    {
        if (!$this->isDict($node)) {
            // dicts in a list or in an "int|string" keyed array are encoded one by one, so that "\JSON_FORCE_OBJECT" can be used for each of them
            if ($splitDictLists && ($this->shouldForceObject($node->getItemNode()) || $this->shouldCastToObject($node->getItemNode()))) {
                return false;
            }
        } elseif ($depth > 0 && $splitDictLists && $this->shouldCastToObject($node)) {
            // only a dict encoded on its own can be cast to an object
            return false;
        }

        foreach ($node->getShapeNodes() as $n) {
            if ($this->shouldCastToObject($n) || ($this->shouldForceObject($n) && !$this->canBeEncodedAsObject($node)) || !$this->canBeEncodedWithJsonEncode($n, $depth + 1, $splitDictLists)) {
                return false;
            }
        }

        return $this->canBeEncodedWithJsonEncode($node->getItemNode(), $depth + 1, $splitDictLists);
    }

    private function shouldCastToObject(DataModelNodeInterface $node): bool
    {
        return $node instanceof CollectionNode && $this->isDict($node) && !$this->canBeEncodedAsObject($node);
    }

    private function isIntKeyedArray(DataModelNodeInterface $node): bool
    {
        return $node instanceof CollectionNode && $node->getType()->isIdentifiedBy(TypeIdentifier::ARRAY) && $this->isList($node);
    }

    private function isUnionOfCollections(CompositeNode $node): bool
    {
        return 1 < \count(array_filter($node->getNodes(), static fn (DataModelNodeInterface $n): bool => $n instanceof CollectionNode));
    }

    /**
     * Determines if the node contains dicts and if "\JSON_FORCE_OBJECT" can be used to encode it.
     */
    private function shouldForceObject(DataModelNodeInterface $node): bool
    {
        return $this->containsDict($node) && $this->canBeEncodedAsObject($node);
    }

    private function containsDict(DataModelNodeInterface $node): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if ($this->containsDict($n)) {
                    return true;
                }
            }

            return false;
        }

        return $node instanceof CollectionNode && $this->isDict($node);
    }

    private function canBeEncodedAsObject(DataModelNodeInterface $node): bool
    {
        if ($node instanceof CompositeNode) {
            foreach ($node->getNodes() as $n) {
                if (!$this->canBeEncodedAsObject($n)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof CollectionNode) {
            return $this->isDict($node) && $this->canBeEncodedAsObject($node->getItemNode());
        }

        return $node instanceof BackedEnumNode || $node instanceof ScalarNode && $node->getType()->isIdentifiedBy(TypeIdentifier::INT, TypeIdentifier::FLOAT, TypeIdentifier::STRING, TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE, TypeIdentifier::NULL);
    }

    private function isList(CollectionNode $node): bool
    {
        $keyType = $node->getType()->getCollectionKeyType();

        return $keyType instanceof BuiltinType && TypeIdentifier::INT === $keyType->getTypeIdentifier();
    }

    private function isDict(CollectionNode $node): bool
    {
        $keyType = $node->getType()->getCollectionKeyType();

        return $keyType instanceof BuiltinType && TypeIdentifier::STRING === $keyType->getTypeIdentifier();
    }
}
