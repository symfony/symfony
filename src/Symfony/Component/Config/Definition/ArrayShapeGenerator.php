<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition;

use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Loader\ParamConfigurator;

/**
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
final class ArrayShapeGenerator
{
    /**
     * @param (\Closure(string $alias): ?string)|null $resolveAlias Returns the name of the type describing the configuration rooted at the given name, or null when unknown
     */
    public static function generate(NodeInterface $node, ?\Closure $resolveAlias = null): string
    {
        // "*/" anywhere in the shape (a comment, an enum value, a node name) would prematurely
        // close the surrounding doc block, so the slash is escaped to keep the value readable
        return str_replace(['*/', "\n"], ['*\/', "\n * "], self::doGeneratePhpDoc($node, 1, $resolveAlias));
    }

    private static function doGeneratePhpDoc(NodeInterface $node, int $nestingLevel = 1, ?\Closure $resolveAlias = null): string
    {
        if ($node instanceof BaseNode && null !== ($alias = $node->getAttribute('alias_of')) && null !== $type = $resolveAlias?->__invoke($alias)) {
            return $type;
        }

        if (!$node instanceof ArrayNode) {
            $typeString = match (true) {
                $node instanceof BooleanNode => $node->hasDefaultValue() && null === $node->getDefaultValue() ? 'bool|null' : 'bool',
                $node instanceof StringNode => 'string',
                $node instanceof NumericNode => self::handleNumericNode($node).($node->hasDefaultValue() && null === $node->getDefaultValue() ? '|null' : ''),
                $node instanceof EnumNode => $node->getPermissibleValues('|', false),
                $node instanceof ScalarNode => 'scalar|null',
                default => 'mixed',
            };

            if ('mixed' === $typeString) {
                return $typeString;
            }

            if ($node instanceof BaseNode && \in_array(ExprBuilder::TYPE_ARRAY, $node->getNormalizedTypes(), true)) {
                $typeString = 'array<mixed>|'.$typeString;
            }

            if ($node instanceof StringNode && $node->hasDefaultValue() && null === $node->getDefaultValue()) {
                $typeString .= '|null';
            }

            if ($node instanceof EnumNode && $node->hasDefaultValue() && null === $node->getDefaultValue() && !\in_array(null, $node->getValues(), true)) {
                $typeString .= '|null';
            }

            if (str_ends_with($typeString, '|null')) {
                return substr_replace($typeString, '|\\'.ParamConfigurator::class, -5, 0);
            }

            return $typeString.'|\\'.ParamConfigurator::class;
        }

        $prefix = implode('', \array_map(static fn (string $type) => $type.'|', self::getAlternativeTypes($node)));

        if ($node instanceof PrototypedArrayNode) {
            $isHashmap = (bool) $node->getKeyAttribute();
            $arrayShape = ($isHashmap ? 'array<' : 'list<').self::doGeneratePhpDoc($node->getPrototype(), $nestingLevel, $resolveAlias).'>';

            return $prefix.$arrayShape;
        }

        if (!($children = $node->getChildren()) && !$node->getParent() instanceof PrototypedArrayNode) {
            return $prefix.'array<mixed>';
        }

        $elementsAtParentLevel = array_filter($children, static fn (NodeInterface $child) => $child instanceof PrototypedArrayNode && null !== $child->getAttribute('elements_at_parent_level'));

        $arrayShape = \sprintf("array{%s\n", self::generateInlinePhpDocForNode($node));
        $arrayShape .= self::generateArrayShapeChildren($node, $children, $nestingLevel, $resolveAlias);

        if ($node->shouldIgnoreExtraKeys() || (!$elementsAtParentLevel && \in_array(ExprBuilder::TYPE_ANY, $node->getNormalizedTypes(), true))) {
            $arrayShape .= str_repeat('    ', $nestingLevel)."...<string, mixed>\n";
        }

        $arrayShape = $arrayShape.str_repeat('    ', $nestingLevel - 1).'}';

        foreach ($elementsAtParentLevel as $child) {
            $element = $child->getPrototype();

            if (!$element instanceof ArrayNode) {
                continue;
            }

            // the keys of the elements of the child are given in this node instead of in the child
            $siblings = array_filter($children, static fn (NodeInterface $sibling) => $sibling !== $child);
            // the key that names the elements is consumed by the child, so the elements cannot provide it
            $keyAttribute = $child->getKeyAttribute();
            $elementChildren = null === $keyAttribute ? $element->getChildren() : array_diff_key($element->getChildren(), [$keyAttribute => true]);

            $arrayShape .= \sprintf("|array{\n%s%s%s%s}",
                self::generateArrayShapeChildren($node, $siblings, $nestingLevel, $resolveAlias),
                self::generateArrayShapeChildren($element, $elementChildren, $nestingLevel, $resolveAlias),
                $element->shouldIgnoreExtraKeys() ? str_repeat('    ', $nestingLevel)."...<string, mixed>\n" : '',
                str_repeat('    ', $nestingLevel - 1),
            );
        }

        return $prefix.$arrayShape;
    }

    /**
     * @param array<string, NodeInterface> $children
     */
    private static function generateArrayShapeChildren(ArrayNode $parent, array $children, int $nestingLevel, ?\Closure $resolveAlias): string
    {
        $arrayShape = '';

        foreach ($children as $child) {
            $arrayShape .= str_repeat('    ', $nestingLevel).self::dumpNodeKey($child, $parent).': ';

            $arrayShape .= self::doGeneratePhpDoc($child, 1 + $nestingLevel, $resolveAlias);

            $arrayShape .= \sprintf(",%s\n", !$child instanceof ArrayNode ? self::generateInlinePhpDocForNode($child) : '');
        }

        return $arrayShape;
    }

    private static function dumpNodeKey(NodeInterface $node, ?ArrayNode $parent = null): string
    {
        $name = $node->getName();
        $quoted = str_starts_with($name, '@')
            || \in_array(strtolower($name), ['int', 'float', 'bool', 'null', 'scalar'], true)
            || strpbrk($name, '\'"');

        if ($quoted) {
            $name = "'".addslashes($name)."'";
        }

        $optional = !$node->isRequired() || ($parent instanceof ArrayNode && $parent->shouldPerformDeepMerging());

        return $name.($optional ? '?' : '');
    }

    private static function handleNumericNode(NumericNode $node): string
    {
        // We could use int<%s, %s> but PhpStorm doesn't support it yet
        // $min = $node->getMin() ?? 'min';
        // $max = $node->getMax() ?? 'max';

        if ($node instanceof IntegerNode) {
            return 'int';
        }
        if ($node instanceof FloatNode) {
            return 'float';
        }

        return 'int|float';
    }

    private static function generateInlinePhpDocForNode(BaseNode $node): string
    {
        $comment = '';
        if ($node->isDeprecated()) {
            $comment .= ' // Deprecated: '.$node->getDeprecation($node->getName(), $node->getPath())['message'];
        }

        if ($info = $node->getInfo()) {
            $comment .= ' // '.$info;
        }

        if ($node->getAttribute('resolves_at_compile_time', false)) {
            $comment .= ' // Resolved at compile time';
        }

        if ((!$node instanceof ArrayNode || ($node = $node->getParent()) instanceof PrototypedArrayNode) && $node->hasDefaultValue()) {
            $comment .= ' // Default: '.json_encode($node->getDefaultValue(), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION);
        }

        return rtrim(preg_replace('/\s+/', ' ', $comment));
    }

    /**
     * Returns the types that an array node accepts next to arrays.
     *
     * @return list<string>
     */
    private static function getAlternativeTypes(ArrayNode $node): array
    {
        // The root of a configuration is always an array
        $isRoot = null === $node->getParent();

        $elementsAtParentLevel = array_filter($node->getChildren(), static fn (NodeInterface $child) => $child instanceof PrototypedArrayNode && null !== $child->getAttribute('elements_at_parent_level'));

        if (!$isRoot && !$elementsAtParentLevel && \in_array(ExprBuilder::TYPE_ANY, $node->getNormalizedTypes(), true)) {
            // The closure can turn any value into a valid one
            return ['null', 'scalar', '\\'.ParamConfigurator::class];
        }

        $types = array_diff($node->getNormalizedTypes(), [ExprBuilder::TYPE_ARRAY, ExprBuilder::TYPE_ANY]);

        if ($node->hasDefaultValue() && null === $node->getDefaultValue()) {
            $types[] = 'null';
        }

        if ($node->getAttribute('can_be_unset')) {
            $types[] = 'false';
        }

        // An empty array does not satisfy a minimum number of elements
        $acceptsEmptyArray = !$node instanceof PrototypedArrayNode || !$node->getMinNumberOfElements();

        foreach ($isRoot ? [] : $node->getEquivalentValues() as [$value, $equivalent]) {
            if (\is_array($equivalent) && ($equivalent || $acceptsEmptyArray)) {
                $types[] = json_encode($value, \JSON_THROW_ON_ERROR);
            }
        }

        if (false !== $backedEnumIndex = array_search(ExprBuilder::TYPE_BACKED_ENUM, $types, true)) {
            $types[$backedEnumIndex] = '\BackedEnum';
        }

        if (array_intersect($types, [ExprBuilder::TYPE_STRING, '\BackedEnum'])) {
            $types[] = '\\'.ParamConfigurator::class;
        }

        if (!array_diff(['false', 'true'], $types)) {
            $types[] = ExprBuilder::TYPE_BOOL;
        }

        if (\in_array(ExprBuilder::TYPE_BOOL, $types, true)) {
            $types = array_diff($types, ['false', 'true']);
        }

        $types = array_unique($types);
        sort($types);

        return $types;
    }
}
