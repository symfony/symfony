<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Dumper;

use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\BooleanNode;
use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Definition\EnumNode;
use Symfony\Component\Config\Definition\IntegerNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\NumericNode;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\Definition\ScalarNode;
use Symfony\Component\Config\Definition\StringNode;
use Symfony\Component\Config\Definition\VariableNode;

/**
 * Dumps a JSON Schema from a Node definition.
 *
 * @author Jérôme Tamarelle<jerome@tamarelle.net>
 */
final class JsonSchemaDumper
{
    private const PARAMETERIZABLE_DEFS = [
        'string' => ['type' => 'string'],
        'string_null' => ['type' => ['string', 'null']],
        'boolean' => ['type' => 'boolean'],
        'boolean_null' => ['type' => ['boolean', 'null']],
        'integer' => ['type' => 'integer'],
        'integer_null' => ['type' => ['integer', 'null']],
        'number' => ['type' => 'number'],
        'number_null' => ['type' => ['number', 'null']],
    ];

    private const STRUCTURAL_DEFS = [
        'variable' => ['type' => ['array', 'boolean', 'null', 'number', 'object', 'string']],
        'scalar' => ['type' => ['boolean', 'null', 'number', 'string']],
        'array' => ['type' => 'array'],
        'array_null' => ['type' => ['array', 'null']],
        // PHP decodes an empty map and an empty list to the same array, so a map accepts an empty list
        'object' => ['type' => ['object', 'array'], 'maxItems' => 0],
        'object_null' => ['type' => ['object', 'array', 'null'], 'maxItems' => 0],
    ];

    private array $typeDefs;
    private bool $inListItem = false;

    /**
     * @param array<array<string, mixed>>             $parameterSchemas additional JSON Schema fragments included as anyOf options for scalar and structural nodes
     * @param (\Closure(string $alias): ?string)|null $resolveAlias     returns the "$ref" pointer to the schema of the configuration rooted at the given name, or null when unknown
     */
    public function __construct(
        private readonly array $parameterSchemas = [],
        private readonly ?\Closure $resolveAlias = null,
    ) {
        $this->typeDefs = $this->buildTypeDefs();
    }

    /**
     * Returns all shared definitions nested under "types".
     * In a full schema, include this under "$defs" so that "$ref": "#/$defs/types/..." resolves correctly.
     *
     * @return array{types: array<string, mixed>}
     */
    public function getAllDefs(): array
    {
        $defs = array_merge(self::STRUCTURAL_DEFS, $this->typeDefs);

        // Array nodes can turn booleans into an empty array or accept false to unset the node.
        foreach (['array', 'array_null', 'object', 'object_null'] as $type) {
            $defs[$type.'_or_false'] = ['anyOf' => [$defs[$type], ['const' => false]]];
            $defs[$type.'_or_true'] = ['anyOf' => [$defs[$type], ['const' => true]]];
            $defs[$type.'_or_boolean'] = ['anyOf' => [$defs[$type], ['type' => 'boolean']]];
        }

        return ['types' => $defs];
    }

    /**
     * Dump a full JSON Schema from the given root node.
     *
     * @param array<string, mixed> $meta Additional attributes to include in the schema root
     */
    public function dump(NodeInterface $node, array $meta = []): array
    {
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            ...$meta,
            '$defs' => $this->getAllDefs(),
            ...$this->dumpNode($node),
        ];
    }

    public function dumpNode(NodeInterface $node): array
    {
        $elementsAtParentLevel = $node instanceof ArrayNode ? $this->getChildrenWithElementsAtParentLevel($node) : [];
        $acceptsAnyValue = !$elementsAtParentLevel && $node instanceof BaseNode && \in_array(ExprBuilder::TYPE_ANY, $node->getNormalizedTypes(), true);

        if ($node instanceof BaseNode && null !== ($alias = $node->getAttribute('alias_of')) && null !== $ref = $this->resolveAlias?->__invoke($alias)) {
            $schema = ['$ref' => $ref];
        } elseif ($acceptsAnyValue) {
            // the closure can turn any value into a valid one
            $schema = ['$ref' => '#/$defs/types/variable'];
        } elseif ($node instanceof PrototypedArrayNode) {
            $prototypeSchema = $this->dumpPrototype($node);

            if ($node->getKeyAttribute()) {
                $schema = [
                    '$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'object_null' : 'object'),
                    'additionalProperties' => $prototypeSchema,
                ];

                if ($min = $node->getMinNumberOfElements()) {
                    $schema['minProperties'] = $min;
                    $schema['minItems'] = $min;
                }

                // Only list items that are arrays need the key attribute, so a map of scalars also accepts the equivalent list form.
                // A normalization closure rewrites the input before that rule applies, so such a map accepts it too.
                if ($node->getPrototype() instanceof ScalarNode || $node->hasNormalizationClosures() && !$node->getPrototype() instanceof ArrayNode) {
                    $listSchema = [
                        '$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'array_null' : 'array'),
                        'items' => $prototypeSchema,
                    ];

                    if ($node->getMinNumberOfElements()) {
                        $listSchema['minItems'] = $node->getMinNumberOfElements();
                    }

                    $schema = ['anyOf' => [$schema, $listSchema]];
                } elseif ($wrappedTypes = $node->getAttribute('wraps_scalars_into_list')) {
                    // acceptAndWrap() wraps a scalar into a list of one item, so a list of such scalars is valid too
                    $schema = ['anyOf' => [$schema, [
                        '$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'array_null' : 'array'),
                        'items' => $this->dumpTypes($wrappedTypes),
                    ]]];
                }
            } else {
                $schema = [
                    '$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'array_null' : 'array'),
                    'items' => $prototypeSchema,
                ];

                if ($node->getMinNumberOfElements()) {
                    $schema['minItems'] = $node->getMinNumberOfElements();
                }

                $schema = ['anyOf' => [$schema, $this->dumpMapOfItems($node)]];
            }
        } elseif ($node instanceof ArrayNode) {
            $schema = ['$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'object_null' : 'object')];
            $schema = [...$schema, ...$this->dumpArrayNodeProperties($node)];

            if (null !== $key = $this->wrapsArraysInto($node)) {
                $schema = ['anyOf' => [$schema, ...$this->dumpWrappedArrays($node, $key, $schema)]];
            }

            foreach ($elementsAtParentLevel as $child) {
                $schema = ['anyOf' => [$schema, ...$this->dumpElementsAtParentLevel($node, $child, $schema)]];
            }
        } elseif ($node instanceof BooleanNode) {
            $schema = ['$ref' => $node->isNullable() ? '#/$defs/types/boolean_null' : '#/$defs/types/boolean'];
        } elseif ($node instanceof StringNode) {
            $schema = ['$ref' => $node->isNullable() ? '#/$defs/types/string_null' : '#/$defs/types/string'];
        } elseif ($node instanceof EnumNode) {
            $enumValues = [];
            foreach ($node->getValues() as $case) {
                if ($case instanceof \BackedEnum) {
                    $enumValues[] = \sprintf('!php/enum %s::%s', $case::class, $case->name);
                    $enumValues[] = $case->value;
                } elseif ($case instanceof \UnitEnum) {
                    $enumValues[] = \sprintf('!php/enum %s::%s', $case::class, $case->name);
                } else {
                    $enumValues[] = $case;
                }
            }
            if (null !== $node->getEnumFqcn() && !\in_array(null, $enumValues, true)) {
                // a node bound to an enum FQCN accepts null and maps it to null
                $enumValues[] = null;
            }
            $schema = ['enum' => $enumValues];
            if ($this->parameterSchemas) {
                $schema = ['anyOf' => [$schema, ...$this->parameterSchemas]];
            }
        } elseif ($node instanceof NumericNode) {
            $type = $node instanceof IntegerNode ? 'integer' : 'number';
            $schema = ['$ref' => '#/$defs/types/'.($node->isNullable() ? $type.'_null' : $type)];

            if (null !== $node->getMin()) {
                $schema['minimum'] = $node->getMin();
            }

            if (null !== $node->getMax()) {
                $schema['maximum'] = $node->getMax();
            }
        } elseif ($node instanceof ScalarNode) {
            $schema = ['$ref' => '#/$defs/types/scalar'];
        } elseif ($node instanceof VariableNode) {
            $schema = ['$ref' => '#/$defs/types/variable'];
        } else {
            $schema = ['type' => ['null']];
        }

        if ($node instanceof BaseNode) {
            /** @var list<ExprBuilder::TYPE_*> $acceptedTypes */
            $acceptedTypes = $node->getAttribute('_json_schema_accepted_types') ?? [];
            $normalizedTypes = array_diff([
                ...$node->getNormalizedTypes(),
                ...$acceptedTypes,
            ], $node instanceof ScalarNode ? [ExprBuilder::TYPE_ANY] : [ExprBuilder::TYPE_ANY, ExprBuilder::TYPE_ARRAY]);

            if (isset($schema['type']) && $node->hasDefaultValue() && null === $node->getDefaultValue()) {
                $normalizedTypes[] = 'null';
            }

            if ($normalizedTypes && !$acceptsAnyValue) {
                $normalizedTypesSchema = $this->dumpTypes($normalizedTypes);
                if (isset($schema['anyOf'])) {
                    $schema['anyOf'][] = $normalizedTypesSchema;
                } else {
                    $schema = ['anyOf' => [$schema, $normalizedTypesSchema]];
                }
            }

            if ($node->hasDefaultValue() && !($node instanceof ArrayNode && [] === $node->getDefaultValue())) {
                $schema['default'] = $this->dumpDefaultValue($node->getDefaultValue());
            }

            if ($node->getInfo()) {
                $schema['description'] = $node->getInfo();
            }

            if ($node->getExample()) {
                $schema['examples'] = [$node->getExample()];
            }

            if ($node->isDeprecated()) {
                $schema['deprecated'] = true;
                $deprecationMessage = $node->getDeprecationMessage($node);
                if (str_starts_with($deprecationMessage, 'Since ')) {
                    $deprecationMessage = 'Deprecated since '.substr($deprecationMessage, 6);
                }
                $schema['description'] = isset($schema['description'])
                    ? $deprecationMessage."\n\n".$schema['description']
                    : $deprecationMessage;
            }
        }

        if (\is_array($schema['type'] ?? null) && 1 === \count($schema['type'])) {
            $schema['type'] = $schema['type'][0];
        }

        return $schema;
    }

    /**
     * Returns the type of the array shape of a node, including the booleans accepted by the node.
     */
    private function arrayShapeTypeRef(ArrayNode $node, string $type): string
    {
        // the type form of the schema already accepts booleans, as for canBeEnabled() nodes
        $acceptsBooleans = \in_array(ExprBuilder::TYPE_BOOL, [
            ...$node->getNormalizedTypes(),
            ...($node->getAttribute('_json_schema_accepted_types') ?? []),
        ], true);

        if ($acceptsBooleans) {
            return '#/$defs/types/'.$type;
        }

        // an empty array does not satisfy a minimum number of elements, nor the required children of a list item
        $rejectsEmptyArray = $node instanceof PrototypedArrayNode
            ? $node->getMinNumberOfElements() > 0
            : $this->inListItem && array_any($node->getChildren(), static fn (NodeInterface $child) => $child->isRequired());

        $acceptsFalse = $node->getAttribute('can_be_unset', false);
        if (!$rejectsEmptyArray) {
            $acceptsTrue = false;
            foreach ($node->getEquivalentValues() as [$from, $to]) {
                if ([] === $to) {
                    if (true === $from) {
                        $acceptsTrue = true;
                    } elseif (false === $from) {
                        $acceptsFalse = true;
                    }
                }
            }

            if ($acceptsTrue) {
                return '#/$defs/types/'.$type.($acceptsFalse ? '_or_boolean' : '_or_true');
            }
        }

        return '#/$defs/types/'.$type.($acceptsFalse ? '_or_false' : '');
    }

    /**
     * @param array<ExprBuilder::TYPE_*> $types
     */
    private function dumpTypes(array $types): array
    {
        return [
            'type' => array_values(
                array_unique(
                    array_merge(
                        ...array_map(static fn ($type) => match ($type) {
                            ExprBuilder::TYPE_INT => ['integer'],
                            ExprBuilder::TYPE_STRING => ['string'],
                            ExprBuilder::TYPE_BOOL => ['boolean'],
                            ExprBuilder::TYPE_ARRAY => ['array', 'object'],
                            ExprBuilder::TYPE_NULL => ['null'],
                            ExprBuilder::TYPE_BACKED_ENUM => ['string'],
                            ExprBuilder::TYPE_ANY => throw new \UnexpectedValueException('TYPE_ANY is not expected as normalized type.'),
                        }, $types),
                    ),
                ),
            ),
        ];
    }

    private function dumpPrototype(PrototypedArrayNode $node): array
    {
        $inListItem = $this->inListItem;
        $this->inListItem = $inListItem || !$node->getKeyAttribute();

        try {
            return $this->dumpNode($node->getPrototype());
        } finally {
            $this->inListItem = $inListItem;
        }
    }

    /**
     * Describes the keys declared by the children of an array node.
     *
     * @return array<string, mixed>
     */
    private function dumpArrayNodeProperties(ArrayNode $node): array
    {
        $schema = [];
        $children = $node->getChildren();

        foreach ($children as $child) {
            $schema['properties'] ??= [];
            $schema['properties'][$child->getName()] = $this->dumpNode($child);
            // another file can provide the child, except in the items of a list, which are never merged
            if ($this->inListItem && $child->isRequired()) {
                $schema['required'] ??= [];
                $schema['required'][] = $child->getName();
            }
        }

        foreach ($node->getXmlRemappings() as [$singular, $plural]) {
            if (!isset($children[$plural]) || isset($children[$singular])) {
                continue;
            }

            // a pattern accepts the singular key without proposing it to completion
            $schema['patternProperties']['^'.preg_quote($singular).'$'] = $children[$plural] instanceof PrototypedArrayNode && !$children[$plural]->getKeyAttribute()
                ? ['anyOf' => [$this->dumpPrototype($children[$plural]), $this->withoutMapForms($schema['properties'][$plural])]]
                : ['$ref' => '#/$defs/types/variable'];
        }

        if (isset($schema['properties'])) {
            $schema['additionalProperties'] = $node->shouldIgnoreExtraKeys();
        }

        return $schema;
    }

    /**
     * Returns the children whose elements can be given in this node instead of in the child.
     *
     * @return list<PrototypedArrayNode>
     */
    private function getChildrenWithElementsAtParentLevel(ArrayNode $node): array
    {
        return array_values(array_filter(
            $node->getChildren(),
            static fn (NodeInterface $child) => $child instanceof PrototypedArrayNode && null !== $child->getAttribute('elements_at_parent_level'),
        ));
    }

    /**
     * Describes the elements of the given child as the parent node accepts them.
     *
     * The keys of the elements are given next to the keys of the parent node, which a normalization closure rewrites into the elements of the child.
     *
     * @param array<string, mixed> $schema the schema of the parent node
     *
     * @return list<array<string, mixed>>
     */
    private function dumpElementsAtParentLevel(ArrayNode $node, PrototypedArrayNode $child, array $schema): array
    {
        $element = $child->getPrototype();
        // the key that names the elements is consumed by the child, so the elements cannot provide it
        $keyAttribute = $child->getKeyAttribute();
        $consumedKeys = null === $keyAttribute ? [] : [$keyAttribute];
        $prototypeSchema = $this->dumpPrototype($child);

        $schemas = [];
        foreach ($prototypeSchema['anyOf'] ?? [$prototypeSchema] as $elementSchema) {
            if (!isset($elementSchema['properties'])) {
                if ('#/$defs/types/variable' !== ($elementSchema['$ref'] ?? null) || !$element instanceof ArrayNode) {
                    // the elements have no key that can be given in the parent node
                    continue;
                }

                // the elements accept any value, but the node still declares the keys of the shape
                $elementSchema = $this->dumpArrayNodeProperties($element);
            }

            $flatSchema = $schema;
            unset($flatSchema['properties'][$child->getName()]);

            foreach ($node->getXmlRemappings() as [$singular, $plural]) {
                if ($plural === $child->getName()) {
                    unset($flatSchema['patternProperties']['^'.preg_quote($singular).'$']);
                }
            }

            foreach (['properties', 'patternProperties'] as $key) {
                $elementProperties = $elementSchema[$key] ?? [];

                if ('properties' === $key) {
                    // the keys that name the elements are consumed by the child
                    $elementProperties = array_diff_key($elementProperties, array_flip($consumedKeys));
                }

                foreach ($elementProperties as $name => $propertySchema) {
                    $flatSchema[$key][$name] = $propertySchema;
                }
            }

            if (isset($flatSchema['properties']) && !$flatSchema['properties']) {
                unset($flatSchema['properties']);
            }

            if ($required = array_diff($elementSchema['required'] ?? [], $consumedKeys)) {
                $flatSchema['required'] = [...$flatSchema['required'] ?? [], ...$required];
            }

            $flatSchema['additionalProperties'] = $elementSchema['additionalProperties'] ?? false;

            $schemas[] = $flatSchema;
        }

        return $schemas;
    }

    /**
     * Describes the arrays that normalization wraps into the given child, as they do not set it.
     *
     * @return list<array<string, mixed>>
     */
    private function dumpWrappedArrays(ArrayNode $node, string $key, array $schema): array
    {
        $excludedKeys = [$key];
        foreach ($node->getXmlRemappings() as [$singular, $plural]) {
            if ($key === $plural) {
                $excludedKeys[] = $singular;
                unset($schema['patternProperties']['^'.preg_quote($singular).'$']);
            }
        }

        $wrapped = $schema['properties'][$key];
        unset($schema['properties'][$key]);

        $wrappedSchemas = $wrapped['anyOf'] ?? [$wrapped];
        if ('#/$defs/types/variable' === ($wrapped['$ref'] ?? null)) {
            // a variable child takes a list or a map as is
            $wrappedSchemas = [['$ref' => '#/$defs/types/array'], ['$ref' => '#/$defs/types/object']];
        }

        $schemas = [];
        foreach ($wrappedSchemas as $wrappedSchema) {
            $ref = $wrappedSchema['$ref'] ?? '';

            if (str_starts_with($ref, '#/$defs/types/array')) {
                // a list goes into the child as a whole
                $schemas[] = $wrappedSchema;
            } elseif (str_starts_with($ref, '#/$defs/types/object')) {
                unset($wrappedSchema['default'], $wrappedSchema['description'], $wrappedSchema['examples'], $wrappedSchema['deprecated']);

                // the keys that name the other children are not wrapped
                if ($properties = $schema['properties'] + ($wrappedSchema['properties'] ?? [])) {
                    $wrappedSchema['properties'] = $properties;
                }

                if ($patternProperties = ($schema['patternProperties'] ?? []) + ($wrappedSchema['patternProperties'] ?? [])) {
                    $wrappedSchema['patternProperties'] = $patternProperties;
                }

                $wrappedSchema['propertyNames'] = ['not' => ['enum' => $excludedKeys]];
                $schemas[] = $wrappedSchema;
            }
        }

        return $schemas;
    }

    /**
     * Describes the map that a node without key attribute accepts in place of a list, as normalization keeps its keys.
     *
     * @return array<string, mixed>
     */
    private function dumpMapOfItems(PrototypedArrayNode $node): array
    {
        $inListItem = $this->inListItem;
        // the items of a map are merged by key, so another file can provide their children
        $this->inListItem = false;

        try {
            $schema = [
                '$ref' => $this->arrayShapeTypeRef($node, $node->isNullable() ? 'object_null' : 'object'),
                'additionalProperties' => $this->dumpNode($node->getPrototype()),
            ];
        } finally {
            $this->inListItem = $inListItem;
        }

        if ($min = $node->getMinNumberOfElements()) {
            $schema['minProperties'] = $min;
            $schema['minItems'] = $min;
        }

        return $schema;
    }

    /**
     * Removes the map forms from the schema of a list, as normalization wraps a map given to its singular key into a single item.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function withoutMapForms(array $schema): array
    {
        if (!isset($schema['anyOf'])) {
            return $schema;
        }

        $forms = array_values(array_filter($schema['anyOf'], static fn (array $form): bool => !str_starts_with($form['$ref'] ?? '', '#/$defs/types/object')));
        unset($schema['anyOf']);

        return 1 === \count($forms) ? $forms[0] + $schema : ['anyOf' => $forms] + $schema;
    }

    private function wrapsArraysInto(ArrayNode $node): ?string
    {
        if (null !== $key = $node->getAttribute('wraps_arrays_into')) {
            return $key;
        }

        if (null === $key = $node->getAttribute('_json_schema_wraps_arrays_into')) {
            return null;
        }

        if (!isset($node->getChildren()[$key])) {
            throw new \LogicException(\sprintf('The "_json_schema_wraps_arrays_into" hint cannot wrap arrays into "%s" as it is not a child of the node at path "%s".', $key, $node->getPath()));
        }

        return $key;
    }

    private function dumpDefaultValue(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map($this->dumpDefaultValue(...), $value);
        }

        if ($value instanceof \UnitEnum && !$value instanceof \BackedEnum) {
            return \sprintf('!php/enum %s::%s', $value::class, $value->name);
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function buildTypeDefs(): array
    {
        if (!$this->parameterSchemas) {
            return self::PARAMETERIZABLE_DEFS;
        }

        $structuralDefs = array_intersect_key(self::STRUCTURAL_DEFS, array_flip(['array', 'array_null', 'object', 'object_null']));

        return array_map(fn ($def) => ['anyOf' => [$def, ...$this->parameterSchemas]], [...self::PARAMETERIZABLE_DEFS, ...$structuralDefs]);
    }
}
