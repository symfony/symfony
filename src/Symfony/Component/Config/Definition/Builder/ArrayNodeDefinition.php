<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Builder;

use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Exception\InvalidDefinitionException;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;

/**
 * This class provides a fluent interface for defining an array node.
 *
 * @template TParent of NodeParentInterface|null = null
 *
 * @extends NodeDefinition<TParent>
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class ArrayNodeDefinition extends NodeDefinition implements ParentNodeDefinitionInterface
{
    protected bool $performDeepMerging = true;
    protected bool $ignoreExtraKeys = false;
    protected bool $removeExtraKeys = true;
    /**
     * @var NodeDefinition<$this>[]
     */
    protected array $children = [];
    /**
     * @var NodeDefinition<$this>
     */
    protected NodeDefinition $prototype;
    protected bool $atLeastOne = false;
    protected bool $allowNewKeys = true;
    protected ?string $key = null;
    protected bool $removeKeyItem = false;
    protected bool $addDefaults = false;
    protected int|string|array|false|null $addDefaultChildren = false;
    /**
     * @var NodeBuilder<static>
     */
    protected NodeBuilder $nodeBuilder;
    protected bool $normalizeKeys = true;

    private bool $normalizeKeysConfigured = false;
    private ?bool $recursiveNormalizeKeys = null;
    private ?bool $inheritedNormalizeKeys = null;

    /**
     * @var list<ExprBuilder::TYPE_*>|null
     */
    protected ?array $allowedTypes = null;

    /**
     * @param TParent $parent
     */
    public function __construct(?string $name, ?NodeParentInterface $parent = null)
    {
        parent::__construct($name, $parent);

        $this->nullEquivalent = [];
        $this->trueEquivalent = [];
    }

    /**
     * @return $this
     */
    public function defaultValue(mixed $value): static
    {
        $this->nullEquivalent = null === $value ? null : [];

        return parent::defaultValue($value);
    }

    /**
     * @param NodeBuilder<static> $builder
     */
    public function setBuilder(NodeBuilder $builder): void
    {
        $this->nodeBuilder = $builder;
    }

    /**
     * Allows alternative types and wraps them into arrays.
     *
     * An array is wrapped into the child named by the key when it does not set this child, except for its keys that name other children.
     * For a list of arrays, a map is accepted too: each of its keys goes into the child named by the key of its item, unless the item sets this child.
     *
     * @param list<ExprBuilder::TYPE_INT|ExprBuilder::TYPE_STRING|ExprBuilder::TYPE_BOOL|ExprBuilder::TYPE_NULL|ExprBuilder::TYPE_BACKED_ENUM|ExprBuilder::TYPE_ARRAY> $allowedTypes
     * @param string|null                                                                                                                                              $key          The key to wrap the value in
     *
     * @return $this
     */
    public function acceptAndWrap(array $allowedTypes, ?string $key = null): static
    {
        // arrays are accepted anyway, so they do not replace the types declared by the normalization closures
        $this->allowedTypes = array_values(array_diff($allowedTypes, [ExprBuilder::TYPE_ARRAY]));

        if (null === $key && $this->allowedTypes) {
            // scalars are wrapped into a list of one item, which tells JsonSchemaDumper that a list of them is valid too
            $this->attribute('wraps_scalars_into_list', $this->allowedTypes);
        }

        foreach ($allowedTypes as $type) {
            if (ExprBuilder::TYPE_ARRAY === $type) {
                $this->attribute('wraps_arrays_into', $key ?? throw new \InvalidArgumentException('Wrapping arrays requires the name of the child to wrap them into.'));

                continue;
            }

            $this->beforeNormalization()->ifTrue(match ($type) {
                ExprBuilder::TYPE_INT => is_int(...),
                ExprBuilder::TYPE_STRING => is_string(...),
                ExprBuilder::TYPE_BOOL => is_bool(...),
                ExprBuilder::TYPE_NULL => is_null(...),
                ExprBuilder::TYPE_BACKED_ENUM => static fn ($v) => $v instanceof \BackedEnum,
            })->then(static fn ($v) => [$key ?? 0 => $v])->allowedTypes = $type;
        }

        return $this;
    }

    /**
     * Declares that the elements of this node can also be given in the parent node.
     *
     * The parent node must have a beforeNormalization() closure that rewrites those keys into the elements of this node.
     * The declaration is descriptive: it tells JsonSchemaDumper and ArrayShapeGenerator that the parent accepts the keys of the elements of this node, so that they dump a shape for them instead of accepting any value.
     *
     * The key that names the elements, if any, is not part of their shape, as the child consumes it.
     * The keys of the parent node cannot be declared by the elements too, as they could not be told apart when they are given at the level of the parent.
     *
     * The prototype of this node must be an array with children.
     * Only one child of the parent node can make this declaration, and the parent node cannot also wrap arrays with acceptAndWrap().
     *
     * @return $this
     */
    public function acceptElementsAtParentLevel(): static
    {
        $this->attribute('elements_at_parent_level', true);

        return $this;
    }

    /**
     * @return NodeBuilder<static>
     */
    public function children(): NodeBuilder
    {
        return $this->getNodeBuilder();
    }

    /**
     * Sets a prototype for child nodes.
     *
     * @template T of 'array'|'variable'|'scalar'|'string'|'boolean'|'integer'|'float'|'enum'
     *
     * @param T $type
     *
     * @return (
     *    T is 'array' ? ArrayNodeDefinition<$this>
     *    : (T is 'variable' ? VariableNodeDefinition<$this>
     *    : (T is 'scalar' ? ScalarNodeDefinition<$this>
     *    : (T is 'string' ? StringNodeDefinition<$this>
     *    : (T is 'boolean' ? BooleanNodeDefinition<$this>
     *    : (T is 'integer' ? IntegerNodeDefinition<$this>
     *    : (T is 'float' ? FloatNodeDefinition<$this>
     *    : (T is 'enum' ? EnumNodeDefinition<$this>
     *    : NodeDefinition<$this>)))))))
     * )
     */
    public function prototype(string $type): NodeDefinition
    {
        return $this->prototype = $this->getNodeBuilder()->node(null, $type)->setParent($this);
    }

    /**
     * @return VariableNodeDefinition<$this>
     */
    public function variablePrototype(): VariableNodeDefinition
    {
        return $this->prototype('variable');
    }

    /**
     * @return ScalarNodeDefinition<$this>
     */
    public function scalarPrototype(): ScalarNodeDefinition
    {
        return $this->prototype('scalar');
    }

    /**
     * @return StringNodeDefinition<$this>
     */
    public function stringPrototype(): StringNodeDefinition
    {
        return $this->prototype('string');
    }

    /**
     * @return BooleanNodeDefinition<$this>
     */
    public function booleanPrototype(): BooleanNodeDefinition
    {
        return $this->prototype('boolean');
    }

    /**
     * @return IntegerNodeDefinition<$this>
     */
    public function integerPrototype(): IntegerNodeDefinition
    {
        return $this->prototype('integer');
    }

    /**
     * @return FloatNodeDefinition<$this>
     */
    public function floatPrototype(): FloatNodeDefinition
    {
        return $this->prototype('float');
    }

    /**
     * @return self<$this>
     */
    public function arrayPrototype(): self
    {
        return $this->prototype('array');
    }

    /**
     * @return EnumNodeDefinition<$this>
     */
    public function enumPrototype(): EnumNodeDefinition
    {
        return $this->prototype('enum');
    }

    /**
     * Adds the default value if the node is not set in the configuration.
     *
     * This method is applicable to concrete nodes only (not to prototype nodes).
     * If this function has been called and the node is not set during the finalization
     * phase, it's default value will be derived from its children default values.
     *
     * @return $this
     */
    public function addDefaultsIfNotSet(): static
    {
        $this->addDefaults = true;

        return $this;
    }

    /**
     * Adds children with a default value when none are defined.
     *
     * This method is applicable to prototype nodes only.
     *
     * @param int|string|array|null $children The number of children|The child name|The children names to be added
     *
     * @return $this
     */
    public function addDefaultChildrenIfNoneSet(int|string|array|null $children = null): static
    {
        $this->addDefaultChildren = $children;

        return $this;
    }

    /**
     * Requires the node to have at least one element.
     *
     * This method is applicable to prototype nodes only.
     *
     * @return $this
     */
    public function requiresAtLeastOneElement(): static
    {
        $this->atLeastOne = true;

        return $this;
    }

    /**
     * Disallows adding news keys in a subsequent configuration.
     *
     * If used all keys have to be defined in the same configuration file.
     *
     * @return $this
     */
    public function disallowNewKeysInSubsequentConfigs(): static
    {
        $this->allowNewKeys = false;

        return $this;
    }

    /**
     * Sets a normalization rule for XML configurations.
     *
     * @param string      $singular The key to remap
     * @param string|null $plural   The plural of the key for irregular plurals
     *
     * @return $this
     */
    public function fixXmlConfig(string $singular, ?string $plural = null): static
    {
        $this->normalization()->remap($singular, $plural);

        return $this;
    }

    /**
     * Sets the attribute which value is to be used as key.
     *
     * This is useful when you have an indexed array that should be an
     * associative array. You can select an item from within the array
     * to be the key of the particular item. For example, if "id" is the
     * "key", then:
     *
     *     [
     *         ['id' => 'my_name', 'foo' => 'bar'],
     *     ];
     *
     *   becomes
     *
     *     [
     *         'my_name' => ['foo' => 'bar'],
     *     ];
     *
     * If you'd like "'id' => 'my_name'" to still be present in the resulting
     * array, then you can set the second argument of this method to false.
     *
     * This method is applicable to prototype nodes only.
     *
     * @param string $name          The name of the key
     * @param bool   $removeKeyItem Whether or not the key item should be removed
     *
     * @return $this
     */
    public function useAttributeAsKey(string $name, bool $removeKeyItem = true): static
    {
        $this->key = $name;
        $this->removeKeyItem = $removeKeyItem;

        return $this;
    }

    /**
     * Sets whether the node can be unset.
     *
     * @return $this
     */
    public function canBeUnset(bool $allow = true): static
    {
        $this->merge()->allowUnset($allow);

        return $this;
    }

    /**
     * Adds an "enabled" boolean to enable the current section.
     *
     * By default, the section is disabled. If any configuration is specified then
     * the node will be automatically enabled:
     *
     * enableableArrayNode: {enabled: true, ...}   # The config is enabled & default values get overridden
     * enableableArrayNode: ~                      # The config is enabled & use the default values
     * enableableArrayNode: true                   # The config is enabled & use the default values
     * enableableArrayNode: {other: value, ...}    # The config is enabled & default values get overridden
     * enableableArrayNode: {enabled: false, ...}  # The config is disabled
     * enableableArrayNode: false                  # The config is disabled
     *
     * @param string|null $info A description of what happens when the node is enabled or disabled
     *
     * @return $this
     */
    public function canBeEnabled(?string $info = null): static
    {
        $disabledNode = $this
            ->attribute('auto_enable', true)
            ->addDefaultsIfNotSet()
            ->treatFalseLike(['enabled' => false])
            ->treatTrueLike(['enabled' => true])
            ->treatNullLike(['enabled' => true])
            ->beforeNormalization()
                ->ifArray()
                ->then(static function ($v) {
                    $v['enabled'] ??= true;

                    return $v;
                })
            ->end()
            ->children()
                ->booleanNode('enabled')
                    ->defaultFalse()
                    ->resolvesAtCompileTime()
        ;

        if ($info) {
            $disabledNode->info($info);
        }

        return $this;
    }

    /**
     * Adds an "enabled" boolean to enable the current section.
     *
     * By default, the section is enabled.
     *
     * @param string|null $info A description of what happens when the node is enabled or disabled
     *
     * @return $this
     */
    public function canBeDisabled(?string $info = null): static
    {
        $enabledNode = $this
            ->attribute('auto_enable', true)
            ->addDefaultsIfNotSet()
            ->treatFalseLike(['enabled' => false])
            ->treatTrueLike(['enabled' => true])
            ->treatNullLike(['enabled' => true])
            ->children()
                ->booleanNode('enabled')
                    ->defaultTrue()
                    ->resolvesAtCompileTime()
        ;

        if ($info) {
            $enabledNode->info($info);
        }

        return $this;
    }

    /**
     * Disables the deep merging of the node.
     *
     * @return $this
     */
    public function performNoDeepMerging(): static
    {
        $this->performDeepMerging = false;

        return $this;
    }

    /**
     * Allows extra config keys to be specified under an array without
     * throwing an exception.
     *
     * Those config values are ignored and removed from the resulting
     * array. This should be used only in special cases where you want
     * to send an entire configuration array through a special tree that
     * processes only part of the array.
     *
     * @param bool $remove Whether to remove the extra keys
     *
     * @return $this
     */
    public function ignoreExtraKeys(bool $remove = true): static
    {
        $this->ignoreExtraKeys = true;
        $this->removeExtraKeys = $remove;

        return $this;
    }

    /**
     * Sets whether to enable key normalization.
     *
     * @return $this
     */
    public function normalizeKeys(bool $bool): static
    {
        $this->normalizeKeys = $bool;
        $this->normalizeKeysConfigured = true;

        return $this;
    }

    /**
     * Sets key normalization for this node and the default for its descendant array nodes.
     *
     * Descendants can override this default with normalizeKeys() or normalizeKeysRecursively().
     *
     * @return $this
     */
    public function normalizeKeysRecursively(bool $bool): static
    {
        $this->recursiveNormalizeKeys = $bool;

        return $this->normalizeKeys($bool);
    }

    public function append(NodeDefinition $node): static
    {
        $this->children[$node->name ?? ''] = $node->setParent($this);

        return $this;
    }

    /**
     * Returns a node builder to be used to add children and prototype.
     *
     * @return NodeBuilder<static>
     */
    protected function getNodeBuilder(): NodeBuilder
    {
        $this->nodeBuilder ??= new NodeBuilder();

        return $this->nodeBuilder->setParent($this);
    }

    protected function createNode(): NodeInterface
    {
        $recursiveNormalizeKeys = $this->recursiveNormalizeKeys ?? $this->inheritedNormalizeKeys;

        if (!isset($this->prototype)) {
            $node = new ArrayNode($this->name, $this->parent, $this->pathSeparator);

            $this->validateConcreteNode($node);

            $node->setAddIfNotSet($this->addDefaults);

            foreach ($this->children as $child) {
                $node->addChild($this->createChildNode($child, $node, $recursiveNormalizeKeys));
            }
        } else {
            $node = new PrototypedArrayNode($this->name, $this->parent, $this->pathSeparator);

            $this->validatePrototypeNode($node);

            if (null !== $this->key) {
                $node->setKeyAttribute($this->key, $this->removeKeyItem);
            }

            if ($this->atLeastOne || !$this->allowEmptyValue) {
                $node->setMinNumberOfElements(1);
            }

            if ($this->default) {
                if (null === $this->defaultValue) {
                    $node->setNullAsDefault();
                } elseif (!\is_array($this->defaultValue)) {
                    throw new \InvalidArgumentException($node->getPath().': the default value of an array node has to be an array or null.');
                } else {
                    $node->setDefaultValue($this->defaultValue);
                }
            }

            if (false !== $this->addDefaultChildren) {
                $node->setAddChildrenIfNoneSet($this->addDefaultChildren);
                if ($this->prototype instanceof self && !isset($this->prototype->prototype)) {
                    $this->prototype->addDefaultsIfNotSet();
                }
            }

            $node->setPrototype($this->createChildNode($this->prototype, $node, $recursiveNormalizeKeys));
        }

        $node->setAllowNewKeys($this->allowNewKeys);
        $node->addEquivalentValue(null, $this->nullEquivalent);
        $node->addEquivalentValue(true, $this->trueEquivalent);
        $node->addEquivalentValue(false, $this->falseEquivalent);
        $node->setPerformDeepMerging($this->performDeepMerging);
        $node->setRequired($this->required);
        $node->setIgnoreExtraKeys($this->ignoreExtraKeys, $this->removeExtraKeys);
        $node->setNormalizeKeys($this->normalizeKeysConfigured ? $this->normalizeKeys : ($recursiveNormalizeKeys ?? $this->normalizeKeys));

        if ($this->deprecation) {
            $node->setDeprecated($this->deprecation['package'], $this->deprecation['version'], $this->deprecation['message']);
        }

        $normalizedTypes = $this->allowedTypes ?? [];

        if (isset($this->normalization)) {
            if (!$normalizedTypes) {
                $normalizedTypes = $this->normalization->declaredTypes;
            } elseif (\in_array(ExprBuilder::TYPE_ANY, $this->normalization->declaredTypes, true)) {
                // the types listed by acceptAndWrap() replace the declared ones, but cannot tell what a closure accepting any value does
                $normalizedTypes[] = ExprBuilder::TYPE_ANY;
            }

            $node->setNormalizationClosures($this->normalization->before);
            $node->setXmlRemappings($this->normalization->remappings);
        }

        $normalizedTypes[] = ExprBuilder::TYPE_ARRAY;

        foreach ([$this->trueEquivalent, $this->falseEquivalent] as $equivalent) {
            if (\is_array($equivalent) && $equivalent) {
                $normalizedTypes[] = ExprBuilder::TYPE_BOOL;
            }
        }

        $node->setNormalizedTypes(array_values(array_unique($normalizedTypes)));

        if (isset($this->merge)) {
            $node->setAllowOverwrite($this->merge->allowOverwrite);
            $node->setAllowFalse($this->merge->allowFalse);
        }

        if (isset($this->validation)) {
            $node->setFinalValidationClosures($this->validation->rules);
        }

        $this->validateElementsAtParentLevel($node);

        return $node;
    }

    /**
     * Validate the configuration of a concrete node.
     *
     * @throws InvalidDefinitionException
     */
    protected function validateConcreteNode(ArrayNode $node): void
    {
        $path = $node->getPath();

        if (null !== $this->key) {
            throw new InvalidDefinitionException(\sprintf('->useAttributeAsKey() is not applicable to concrete nodes at path "%s".', $path));
        }

        if (!$this->allowEmptyValue) {
            throw new InvalidDefinitionException(\sprintf('->cannotBeEmpty() is not applicable to concrete nodes at path "%s".', $path));
        }

        if ($this->atLeastOne) {
            throw new InvalidDefinitionException(\sprintf('->requiresAtLeastOneElement() is not applicable to concrete nodes at path "%s".', $path));
        }

        if ($this->default) {
            throw new InvalidDefinitionException(\sprintf('->defaultValue() is not applicable to concrete nodes at path "%s".', $path));
        }

        if (false !== $this->addDefaultChildren) {
            throw new InvalidDefinitionException(\sprintf('->addDefaultChildrenIfNoneSet() is not applicable to concrete nodes at path "%s".', $path));
        }

        if (isset($this->attributes['elements_at_parent_level'])) {
            throw new InvalidDefinitionException(\sprintf('->acceptElementsAtParentLevel() is not applicable to concrete nodes at path "%s".', $path));
        }

        if (isset($this->attributes['wraps_arrays_into']) && !isset($this->children[$this->attributes['wraps_arrays_into']])) {
            throw new InvalidDefinitionException(\sprintf('->acceptAndWrap() cannot wrap arrays into "%s" as it is not a child of the node at path "%s".', $this->attributes['wraps_arrays_into'], $path));
        }
    }

    /**
     * Validate the configuration of a prototype node.
     *
     * @throws InvalidDefinitionException
     */
    protected function validatePrototypeNode(PrototypedArrayNode $node): void
    {
        $path = $node->getPath();

        if ($this->addDefaults) {
            throw new InvalidDefinitionException(\sprintf('->addDefaultsIfNotSet() is not applicable to prototype nodes at path "%s".', $path));
        }

        if (isset($this->attributes['wraps_arrays_into'])) {
            if (null !== $this->key) {
                throw new InvalidDefinitionException(\sprintf('->acceptAndWrap() cannot wrap arrays into a prototype node that uses ->useAttributeAsKey() at path "%s".', $path));
            }

            if (!$this->prototype instanceof self || !isset($this->prototype->children[$this->attributes['wraps_arrays_into']])) {
                throw new InvalidDefinitionException(\sprintf('->acceptAndWrap() cannot wrap arrays into "%s" as it is not a child of the items of the node at path "%s".', $this->attributes['wraps_arrays_into'], $path));
            }
        }

        if (isset($this->attributes['elements_at_parent_level']) && (!$this->prototype instanceof self || isset($this->prototype->prototype) || !$this->prototype->children)) {
            throw new InvalidDefinitionException(\sprintf('->acceptElementsAtParentLevel() requires the prototype of the node at path "%s" to be an array with children.', $path));
        }

        if (false !== $this->addDefaultChildren) {
            if ($this->default) {
                throw new InvalidDefinitionException(\sprintf('A default value and default children might not be used together at path "%s".', $path));
            }

            if (null !== $this->key && (null === $this->addDefaultChildren || \is_int($this->addDefaultChildren) && $this->addDefaultChildren > 0)) {
                throw new InvalidDefinitionException(\sprintf('->addDefaultChildrenIfNoneSet() should set default children names as ->useAttributeAsKey() is used at path "%s".', $path));
            }

            if (null === $this->key && (\is_string($this->addDefaultChildren) || \is_array($this->addDefaultChildren))) {
                throw new InvalidDefinitionException(\sprintf('->addDefaultChildrenIfNoneSet() might not set default children names as ->useAttributeAsKey() is not used at path "%s".', $path));
            }
        }
    }

    /**
     * @return NodeDefinition<$this>[]
     */
    public function getChildNodeDefinitions(): array
    {
        return $this->children;
    }

    /**
     * Finds a node defined by the given $nodePath.
     *
     * @param string $nodePath The path of the node to find. e.g "doctrine.orm.mappings"
     */
    public function find(string $nodePath): NodeDefinition
    {
        $firstPathSegment = (false === $pathSeparatorPos = strpos($nodePath, $this->pathSeparator))
            ? $nodePath
            : substr($nodePath, 0, $pathSeparatorPos);

        if (null === $node = ($this->children[$firstPathSegment] ?? null)) {
            throw new \RuntimeException(\sprintf('Node with name "%s" does not exist in the current node "%s".', $firstPathSegment, $this->name));
        }

        if (false === $pathSeparatorPos) {
            return $node;
        }

        return $node->find(substr($nodePath, $pathSeparatorPos + \strlen($this->pathSeparator)));
    }

    private function createChildNode(NodeDefinition $definition, ArrayNode $parent, ?bool $normalizeKeys): NodeInterface
    {
        $definition->parent = $parent;
        if (!$definition instanceof self) {
            return $definition->getNode();
        }

        $inheritedNormalizeKeys = $definition->inheritedNormalizeKeys;
        $definition->inheritedNormalizeKeys = $normalizeKeys;
        try {
            return $definition->getNode();
        } finally {
            $definition->inheritedNormalizeKeys = $inheritedNormalizeKeys;
        }
    }

    /**
     * Validates the child that declares its elements as accepted at the level of the given node.
     *
     * A beforeNormalization() closure of the node must rewrite the elements into the child.
     * The keys of the node cannot be declared by the elements too, as they could not be told apart when they are given at the level of the node.
     *
     * @throws InvalidDefinitionException
     */
    private function validateElementsAtParentLevel(ArrayNode $node): void
    {
        $children = array_filter($node->getChildren(), static fn (NodeInterface $child) => $child instanceof PrototypedArrayNode && null !== $child->getAttribute('elements_at_parent_level'));

        if (!$children) {
            return;
        }

        if (1 < \count($children)) {
            throw new InvalidDefinitionException(\sprintf('Only one child of the node "%s" can declare ->acceptElementsAtParentLevel(), found "%s".', $node->getPath(), implode('", "', array_keys($children))));
        }

        $child = reset($children);

        if (isset($this->attributes['wraps_arrays_into'])) {
            throw new InvalidDefinitionException(\sprintf('The node "%s" cannot both wrap arrays into "%s" with ->acceptAndWrap() and accept the elements of "%s" at its level.', $node->getPath(), $this->attributes['wraps_arrays_into'], $child->getName()));
        }

        if (!$node->hasNormalizationClosures()) {
            throw new InvalidDefinitionException(\sprintf('The node "%s" accepts the elements of "%s" at its level but has no beforeNormalization() closure to rewrite them.', $node->getPath(), $child->getName()));
        }

        $element = $child->getPrototype();
        $elementKeys = $element instanceof ArrayNode ? array_keys($element->getChildren()) : [];

        if ($element instanceof ArrayNode) {
            foreach ($element->getXmlRemappings() as [$singular, $plural]) {
                $elementKeys[] = $singular;
            }
        }

        $nodeKeys = array_keys($node->getChildren());
        foreach ($node->getXmlRemappings() as [$singular, $plural]) {
            $nodeKeys[] = $singular;
        }

        if ($duplicatedKeys = array_intersect($nodeKeys, $elementKeys)) {
            throw new InvalidDefinitionException(\sprintf('The node "%s" and the elements of "%s" both declare the key(s) "%s", so they cannot be told apart when they are given at the level of the node.', $node->getPath(), $child->getName(), implode('", "', $duplicatedKeys)));
        }
    }
}
