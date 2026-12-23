<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\PropertySchemaEnricher;

use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\DialectKeywords;
use Symfony\Component\JsonSchema\NullSyntax;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\Type\WrappingTypeInterface;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AbstractComparison;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Cidr;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Country;
use Symfony\Component\Validator\Constraints\Currency;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\DivisibleBy;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\Hostname;
use Symfony\Component\Validator\Constraints\IdenticalTo;
use Symfony\Component\Validator\Constraints\Ip;
use Symfony\Component\Validator\Constraints\IsFalse;
use Symfony\Component\Validator\Constraints\IsNull;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Language;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotEqualTo;
use Symfony\Component\Validator\Constraints\NotIdenticalTo;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Optional;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Time;
use Symfony\Component\Validator\Constraints\Type as TypeConstraint;
use Symfony\Component\Validator\Constraints\Ulid;
use Symfony\Component\Validator\Constraints\Unique;
use Symfony\Component\Validator\Constraints\Url;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\Week;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;

/**
 * Translates the validator constraints of a property into JSON Schema keywords.
 *
 * @experimental
 */
final class ValidatorPropertySchemaEnricher implements PropertySchemaEnricherInterface
{
    /**
     * The JSON types of the values that pass each type of the Type constraint, once serialized.
     *
     * A PHP array can be serialized as a JSON array or object, and a JSON object with sequential keys deserializes to a list.
     */
    private const JSON_TYPES = [
        'bool' => ['boolean'],
        'boolean' => ['boolean'],
        'int' => ['integer'],
        'integer' => ['integer'],
        'long' => ['integer'],
        'float' => ['number'],
        'double' => ['number'],
        'real' => ['number'],
        'number' => ['number'],
        'finite-float' => ['number'],
        'finite-number' => ['number'],
        'numeric' => ['number', 'string'],
        'string' => ['string'],
        'scalar' => ['boolean', 'number', 'string'],
        'array' => ['array', 'object'],
        'list' => ['array', 'object'],
        'associative_array' => ['object'],
        'null' => [],
    ];

    public function __construct(
        private readonly MetadataFactoryInterface $metadataFactory,
    ) {
    }

    public function enrich(PropertySchema $property, Configuration $config, SchemaDocument $document): PropertySchema
    {
        if (!$this->metadataFactory->hasMetadataFor($property->class) || !($metadata = $this->metadataFactory->getMetadataFor($property->class)) instanceof ClassMetadataInterface) {
            return $property;
        }

        $groups = $this->getGroups($metadata, $config);
        $constraints = $this->getConstraints($metadata, $property->property, $groups);
        $rejectsNull = self::rejectsNull($constraints);

        // the generator wraps the reference of the property schema itself
        $schema = self::wrapSubschemaReferences($this->applyAll($constraints, $property->schema, $config->dialect, $property->type, $groups), $config->dialect);

        return $property->withSchema($schema)->withRequired($property->required || $rejectsNull);
    }

    /**
     * Restricts a schema to the values that pass all the given constraints.
     *
     * @param list<Constraint>     $constraints
     * @param array<string, mixed> $schema
     * @param list<string>         $groups
     *
     * @return array<string, mixed>
     */
    private function applyAll(array $constraints, array $schema, Dialect $dialect, ?Type $type, array $groups): array
    {
        $schema = $base = self::rejectsNull($constraints) ? DialectKeywords::withoutNull($schema) : $schema;
        $rejectsEmptyString = self::rejectsEmptyString($constraints);

        foreach ($constraints as $constraint) {
            $schema = self::intersect($schema, $this->apply($constraint, $base, $dialect, $type, $groups, $rejectsEmptyString));
        }

        return $schema;
    }

    /**
     * @param list<Constraint> $constraints
     */
    private static function rejectsNull(array $constraints): bool
    {
        return array_any($constraints, static fn (Constraint $constraint): bool => ($constraint instanceof NotBlank && !$constraint->allowNull) || $constraint instanceof NotNull);
    }

    /**
     * @param list<Constraint> $constraints
     */
    private static function rejectsEmptyString(array $constraints): bool
    {
        return array_any($constraints, static fn (Constraint $constraint): bool => ($constraint instanceof NotBlank || ($constraint instanceof Length && 0 < $constraint->min)) && null === $constraint->normalizer);
    }

    /**
     * @return list<string>
     */
    private function getGroups(ClassMetadataInterface $metadata, Configuration $config): array
    {
        return $config->getValidationGroupNames()
            ?? ($metadata->hasGroupSequence() ? self::flattenGroups($metadata->getGroupSequence()->groups) : [Constraint::DEFAULT_GROUP]);
    }

    /**
     * @param array<string|GroupSequence|array<mixed>> $groups
     *
     * @return list<string>
     */
    private static function flattenGroups(array $groups): array
    {
        $flattened = [];
        foreach ($groups as $group) {
            $flattened = [...$flattened, ...match (true) {
                $group instanceof GroupSequence => self::flattenGroups($group->groups),
                \is_array($group) => self::flattenGroups($group),
                default => [$group],
            }];
        }

        return array_values(array_unique($flattened));
    }

    /**
     * @param list<string> $groups
     *
     * @return list<Constraint>
     */
    private function getConstraints(ClassMetadataInterface $metadata, string $property, array $groups): array
    {
        $constraints = [];

        foreach ($metadata->getPropertyMetadata($property) as $propertyMetadata) {
            foreach ($groups as $group) {
                foreach ($propertyMetadata->findConstraints($group) as $constraint) {
                    self::collectConstraints($constraint, $group, $constraints);
                }
            }
        }

        return array_values($constraints);
    }

    /**
     * @param Constraint|array<Constraint> $nested
     * @param list<string>                 $groups
     *
     * @return list<Constraint>
     */
    private static function getNestedConstraints(Constraint|array $nested, array $groups): array
    {
        $constraints = [];

        foreach ($groups as $group) {
            foreach (\is_array($nested) ? $nested : [$nested] as $constraint) {
                if (null === $constraint->groups || \in_array($group, $constraint->groups, true)) {
                    self::collectConstraints($constraint, $group, $constraints);
                }
            }
        }

        return array_values($constraints);
    }

    /**
     * @param array<int, Constraint> $constraints
     */
    private static function collectConstraints(Constraint $constraint, string $group, array &$constraints): void
    {
        if ($constraint instanceof Sequentially || $constraint instanceof Compound) {
            foreach ($constraint->getNestedConstraints() as $nested) {
                if (null === $nested->groups || \in_array($group, $nested->groups, true)) {
                    self::collectConstraints($nested, $group, $constraints);
                }
            }

            return;
        }

        $constraints[spl_object_id($constraint)] = $constraint;
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string>         $groups
     *
     * @return array<string, mixed>
     */
    private function apply(Constraint $constraint, array $schema, Dialect $dialect, ?Type $type, array $groups, bool $rejectsEmptyString): array
    {
        if (self::hasNormalizer($constraint)) {
            return $schema;
        }

        [$values, $minCount, $maxCount] = \in_array('object', (array) ($schema['type'] ?? []), true) ? ['additionalProperties', 'minProperties', 'maxProperties'] : ['items', 'minItems', 'maxItems'];

        return match (true) {
            $constraint instanceof NotBlank => match (true) {
                null === $constraint->normalizer && (bool) $type?->isIdentifiedBy(TypeIdentifier::STRING) => [...$schema, 'minLength' => 1],
                (bool) $type?->isIdentifiedBy(TypeIdentifier::ARRAY, TypeIdentifier::ITERABLE) => [...$schema, $minCount => 1],
                (bool) $type?->isIdentifiedBy(TypeIdentifier::BOOL) => [...$schema, 'not' => $dialect->const(false)],
                default => $schema,
            },
            $constraint instanceof Length && Length::COUNT_CODEPOINTS === $constraint->countUnit && 0 === strcasecmp('UTF-8', $constraint->charset) => [...$schema, ...array_filter(['minLength' => $constraint->min, 'maxLength' => $constraint->max], self::isSet(...))],
            $constraint instanceof Count => [...$schema, ...array_filter([$minCount => $constraint->min, $maxCount => $constraint->max], self::isSet(...))],
            $constraint instanceof Range => [...$schema, ...array_filter(['minimum' => $constraint->min, 'maximum' => $constraint->max], self::isNumber(...))],
            $constraint instanceof GreaterThan => self::isNumber($constraint->value) && null === $constraint->propertyPath ? [...$schema, ...$dialect->exclusiveMinimum($constraint->value)] : $schema,
            $constraint instanceof GreaterThanOrEqual => self::isNumber($constraint->value) && null === $constraint->propertyPath ? [...$schema, 'minimum' => $constraint->value] : $schema,
            $constraint instanceof LessThan => self::isNumber($constraint->value) && null === $constraint->propertyPath ? [...$schema, ...$dialect->exclusiveMaximum($constraint->value)] : $schema,
            $constraint instanceof LessThanOrEqual => self::isNumber($constraint->value) && null === $constraint->propertyPath ? [...$schema, 'maximum' => $constraint->value] : $schema,
            $constraint instanceof DivisibleBy => self::isNumber($constraint->value) && 0 != $constraint->value && null === $constraint->propertyPath ? [...$schema, 'multipleOf' => abs($constraint->value)] : $schema,
            $constraint instanceof Regex => $constraint->match && null !== ($pattern = $constraint->getHtmlPattern()) ? [...$schema, 'pattern' => '^('.$pattern.')?$'] : $schema,
            $constraint instanceof Choice => $this->applyChoice($constraint, $schema, $values, $minCount, $maxCount),
            $constraint instanceof Unique => [...$schema, 'uniqueItems' => true],
            $constraint instanceof All => $this->applyToValues($constraint, $schema, $values, $dialect, $type, $groups),
            $constraint instanceof AtLeastOneOf => $this->applyAtLeastOneOf($constraint, $schema, $dialect, $type, $groups),
            $constraint instanceof Collection => $this->applyCollection($constraint, $schema, $dialect, $type, $groups),
            $constraint instanceof TypeConstraint => self::applyType($constraint, $schema, $dialect),
            $constraint instanceof EqualTo, $constraint instanceof IdenticalTo => self::isComparable($constraint, $type) ? self::restrict($schema, [$constraint->value], $dialect) : $schema,
            $constraint instanceof NotEqualTo, $constraint instanceof NotIdenticalTo => self::isComparable($constraint, $type) ? [...$schema, 'not' => $dialect->const($constraint->value)] : $schema,
            $constraint instanceof IsTrue => self::restrict($schema, self::isOnly($type, TypeIdentifier::BOOL) ? [true] : [true, 1, '1'], $dialect),
            $constraint instanceof IsFalse => self::restrict($schema, self::isOnly($type, TypeIdentifier::BOOL) ? [false] : [false, 0, '0'], $dialect),
            $constraint instanceof IsNull => DialectKeywords::enum($schema, []),
            $constraint instanceof Blank => DialectKeywords::enum($schema, ['']),
            $constraint instanceof Email => self::format($schema, 'email', $dialect, $rejectsEmptyString),
            $constraint instanceof Url => self::format($schema, $constraint->relativeProtocol ? 'uri-reference' : 'uri', $dialect, $rejectsEmptyString),
            $constraint instanceof Uuid => self::format($schema, 'uuid', $dialect, $rejectsEmptyString),
            $constraint instanceof Ulid => match ($constraint->format) {
                Ulid::FORMAT_BASE_58 => [...$schema, 'pattern' => '^([1-9A-HJ-NP-Za-km-z]{22})?$'],
                Ulid::FORMAT_RFC_4122 => self::format($schema, 'uuid', $dialect, $rejectsEmptyString),
                // the largest ULID is 7ZZZZZZZZZZZZZZZZZZZZZZZZZ
                default => [...self::format($schema, 'ulid', $dialect, $rejectsEmptyString), 'pattern' => '^([0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25})?$'],
            },
            $constraint instanceof Hostname => self::format($schema, 'hostname', $dialect, $rejectsEmptyString),
            $constraint instanceof Ip => match ($constraint->version[0]) {
                '4' => self::format($schema, 'ipv4', $dialect, $rejectsEmptyString),
                '6' => self::format($schema, 'ipv6', $dialect, $rejectsEmptyString),
                default => $schema,
            },
            $constraint instanceof Date => self::format($schema, 'date', $dialect, $rejectsEmptyString),
            $constraint instanceof DateTime => match ($constraint->format) {
                \DateTimeInterface::RFC3339, \DateTimeInterface::RFC3339_EXTENDED => self::format($schema, 'date-time', $dialect, $rejectsEmptyString),
                'Y-m-d' => self::format($schema, 'date', $dialect, $rejectsEmptyString),
                default => $schema,
            },
            $constraint instanceof Country => [...$schema, 'pattern' => $constraint->alpha3 ? '^([A-Z]{3})?$' : '^([A-Z]{2})?$'],
            // alpha-2 codes are completed with alpha-3 codes for the languages that have no alpha-2 code
            $constraint instanceof Language => [...$schema, 'pattern' => $constraint->alpha3 ? '^([a-z]{3})?$' : '^([a-z]{2,3})?$'],
            $constraint instanceof Currency => [...$schema, 'pattern' => '^([A-Z]{3})?$'],
            $constraint instanceof Cidr => [...$schema, 'pattern' => '4' === $constraint->version[0] ? '^(\\d{1,3}(\\.\\d{1,3}){3}/\\d+)?$' : '^([0-9A-Fa-f:.]+/\\d+)?$'],
            $constraint instanceof Week => [...$schema, 'pattern' => '^(\\d{4}-W(0[1-9]|[1-4]\\d|5[0-3]))?$'],
            // the time format of JSON Schema requires a time zone
            $constraint instanceof Time => [...$schema, 'pattern' => $constraint->withSeconds ? '^(([01]\\d|2[0-3]):[0-5]\\d:[0-5]\\d)?$' : '^(([01]\\d|2[0-3]):[0-5]\\d)?$'],
            default => $schema,
        };
    }

    /**
     * Adds a format, which the validators only check on non-empty strings.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function format(array $schema, string $format, Dialect $dialect, bool $rejectsEmptyString): array
    {
        return [...$schema, ...($rejectsEmptyString ? ['format' => $format] : ['anyOf' => [['format' => $format], $dialect->const('')]])];
    }

    /**
     * Tells whether the constraint validates a value transformed by its normalizer.
     */
    private static function hasNormalizer(Constraint $constraint): bool
    {
        return match (true) {
            $constraint instanceof Length,
            $constraint instanceof Regex,
            $constraint instanceof Cidr,
            $constraint instanceof Email,
            $constraint instanceof Url,
            $constraint instanceof Ip,
            $constraint instanceof Uuid => null !== $constraint->normalizer,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function applyChoice(Choice $constraint, array $schema, string $values, string $minCount, string $maxCount): array
    {
        if (!\is_array($constraint->choices) || !$constraint->match) {
            return $schema;
        }

        $choices = array_map(static fn (mixed $choice): mixed => match (true) {
            $choice instanceof \BackedEnum => $choice->value,
            $choice instanceof \UnitEnum => $choice->name,
            default => $choice,
        }, array_values($constraint->choices));

        if (!$constraint->multiple) {
            return DialectKeywords::enum($schema, $choices);
        }

        return [
            ...$schema,
            $values => match ($items = $schema[$values] ?? true) {
                true => ['enum' => $choices],
                false => false,
                default => [...$items, 'enum' => $choices],
            },
            ...array_filter([$minCount => $constraint->min, $maxCount => $constraint->max], self::isSet(...)),
        ];
    }

    /**
     * Applies the constraints of All to the schema of the values of an array, the declared properties of a shape excluded.
     *
     * @param array<string, mixed> $schema
     * @param list<string>         $groups
     *
     * @return array<string, mixed>
     */
    private function applyToValues(All $constraint, array $schema, string $values, Dialect $dialect, ?Type $type, array $groups): array
    {
        if (!array_intersect((array) ($schema['type'] ?? []), ['array', 'object']) || false === ($items = $schema[$values] ?? true)) {
            return $schema;
        }

        $items = true === $items ? [] : $items;
        $constrained = $this->applyAll(self::getNestedConstraints($constraint->constraints, $groups), $items, $dialect, self::getValueType($type), $groups);

        return $constrained === $items ? $schema : [...$schema, $values => $constrained];
    }

    /**
     * Turns each constraint of AtLeastOneOf into a branch of anyOf, unless one of them cannot be described.
     *
     * @param array<string, mixed> $schema
     * @param list<string>         $groups
     *
     * @return array<string, mixed>
     */
    private function applyAtLeastOneOf(AtLeastOneOf $constraint, array $schema, Dialect $dialect, ?Type $type, array $groups): array
    {
        $branches = [];
        // the type decides between the keywords of arrays and objects, and the nullable flag of OpenAPI 3.0 lets null pass the type
        $seed = array_intersect_key($schema, ['type' => true, 'nullable' => true]);

        foreach ($constraint->constraints as $nested) {
            if (null !== $nested->groups && !array_intersect($groups, $nested->groups)) {
                continue;
            }

            // a constraint without constraints of the groups lets every value pass
            if (!$constraints = self::getNestedConstraints($nested, $groups)) {
                return $schema;
            }

            $branch = $this->applyAll($constraints, $seed, $dialect, $type, $groups);

            // the schema next to anyOf already has the type and the nullable flag, unless the branch changes them
            if (array_intersect_key($branch, $seed) === $seed && ($branch['type'] ?? null) === ($seed['type'] ?? null)) {
                $branch = array_diff_key($branch, $seed);
            }

            if ([] === $branch) {
                return $schema;
            }

            $branches[] = $branch;
        }

        return $branches ? [...$schema, 'anyOf' => $branches] : $schema;
    }

    /**
     * Describes the fields of Collection as the properties of an object.
     *
     * @param array<string, mixed> $schema
     * @param list<string>         $groups
     *
     * @return array<string, mixed>
     */
    private function applyCollection(Collection $constraint, array $schema, Dialect $dialect, ?Type $type, array $groups): array
    {
        if (!\in_array('object', (array) ($schema['type'] ?? []), true)) {
            return $schema;
        }

        $properties = $required = [];

        foreach ($constraint->fields as $field => $existence) {
            $field = (string) $field;

            // a field that the type of the property does not allow stays rejected
            if (false === $property = $schema['properties'][$field] ?? $schema['additionalProperties'] ?? true) {
                continue;
            }

            $property = true === $property ? [] : $property;
            $properties[$field] = $this->applyAll(self::getNestedConstraints($existence->constraints, $groups), $property, $dialect, self::getValueType($type), $groups);

            if (!$existence instanceof Optional && !$constraint->allowMissingFields) {
                $required[] = $field;
            }
        }

        return [
            ...$schema,
            ...array_filter(['properties' => $properties, 'required' => $required]),
            ...($constraint->allowExtraFields ? [] : ['additionalProperties' => false]),
        ];
    }

    /**
     * Narrows the JSON type of a schema to the types of the Type constraint.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function applyType(TypeConstraint $constraint, array $schema, Dialect $dialect): array
    {
        $types = [];

        foreach ((array) $constraint->type as $type) {
            // objects, classes, callables and character classes may be serialized as any type
            if (null === $jsonTypes = self::JSON_TYPES[strtolower($type)] ?? null) {
                return $schema;
            }

            $types = [...$types, ...$jsonTypes];
        }

        if (isset($schema['type'])) {
            $narrowed = [];

            foreach ((array) $schema['type'] as $type) {
                $narrowed[] = match (true) {
                    'null' === $type, \in_array($type, $types, true) => $type,
                    'integer' === $type && \in_array('number', $types, true), 'number' === $type && \in_array('integer', $types, true) => 'integer',
                    default => null,
                };
            }

            $narrowed = array_values(array_unique(array_filter($narrowed)));

            if (array_diff($narrowed, ['null'])) {
                $schema['type'] = 1 === \count($narrowed) ? $narrowed[0] : $narrowed;
            }

            return $schema;
        }

        $types = array_values(array_unique($types));
        $nullable = DialectKeywords::allowsNull($schema) && NullSyntax::Unsupported !== $dialect->nullSyntax;

        // the type is set next to the not keyword of NotNull, as it rejects null by itself
        if (['enum' => [null]] === ($schema['not'] ?? null)) {
            unset($schema['not']);
        }

        if (!$types || array_intersect_key($schema, array_flip(['enum', 'const', 'not', 'allOf', 'anyOf', 'oneOf', 'if', '$ref', '$dynamicRef']))) {
            return $schema;
        }

        if (NullSyntax::Union === $dialect->nullSyntax) {
            return [...$schema, 'type' => $nullable ? [...$types, 'null'] : (1 === \count($types) ? $types[0] : $types)];
        }

        // other syntaxes have no type unions
        if (1 < \count($types)) {
            return $schema;
        }

        return [...$schema, 'type' => $types[0], ...($nullable ? ['nullable' => true] : [])];
    }

    /**
     * Tells whether the values equal to the compared value are the JSON values equal to it.
     *
     * The comparison is only described when the property has the type of the compared value.
     * The validator compares a string to a date as a date, IdenticalTo and NotIdenticalTo tell integers from floats, and EqualTo compares numeric strings as numbers.
     * NotEqualTo does too, but rejecting only the compared string keeps the schema broader than the validator.
     */
    private static function isComparable(AbstractComparison $constraint, ?Type $type): bool
    {
        $value = $constraint->value;
        $strict = $constraint instanceof IdenticalTo || $constraint instanceof NotIdenticalTo;

        return null === $constraint->propertyPath && match (true) {
            \is_bool($value) => self::isOnly($type, TypeIdentifier::BOOL),
            \is_int($value) => self::isOnly($type, TypeIdentifier::INT, ...($strict ? [] : [TypeIdentifier::FLOAT])),
            \is_float($value) && is_finite($value) => self::isOnly($type, TypeIdentifier::FLOAT, ...($strict ? [] : [TypeIdentifier::INT])),
            \is_string($value) => self::isOnly($type, TypeIdentifier::STRING) && (!$constraint instanceof EqualTo || !is_numeric($value)),
            default => false,
        };
    }

    /**
     * Tells whether all the values of a type, null excepted, have one of the given builtin types.
     */
    private static function isOnly(?Type $type, TypeIdentifier ...$identifiers): bool
    {
        if ($type instanceof NullableType) {
            $type = $type->getWrappedType();
        }

        return match (true) {
            null === $type => false,
            $type instanceof UnionType => array_all($type->getTypes(), static fn (Type $type): bool => $type->isIdentifiedBy(...$identifiers)),
            default => $type->isIdentifiedBy(...$identifiers),
        };
    }

    /**
     * Restricts a schema to the given values, null included when the schema allows it.
     *
     * @param array<string, mixed> $schema
     * @param list<mixed>          $values
     *
     * @return array<string, mixed>
     */
    private static function restrict(array $schema, array $values, Dialect $dialect): array
    {
        return 1 === \count($values) && !DialectKeywords::allowsNull($schema) ? [...$schema, ...$dialect->const($values[0])] : DialectKeywords::enum($schema, $values);
    }

    private static function getValueType(?Type $type): ?Type
    {
        while ($type instanceof WrappingTypeInterface && !$type instanceof CollectionType) {
            $type = $type->getWrappedType();
        }

        return $type instanceof CollectionType ? $type->getCollectionValueType() : null;
    }

    /**
     * Wraps the references of all the subschemas once the schema is complete, as intersecting a wrapped subschema with another one would bring the reference back.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function wrapSubschemaReferences(array $schema, Dialect $dialect): array
    {
        foreach (['items', 'additionalProperties', 'not'] as $keyword) {
            if (\is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = $dialect->wrapReferenceSiblings(self::wrapSubschemaReferences($schema[$keyword], $dialect));
            }
        }

        foreach (['properties', 'allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach ($schema[$keyword] ?? [] as $key => $subschema) {
                if (\is_array($subschema)) {
                    $schema[$keyword][$key] = $dialect->wrapReferenceSiblings(self::wrapSubschemaReferences($subschema, $dialect));
                }
            }
        }

        return $schema;
    }

    /**
     * Combines two schemas into one that accepts only the values that both of them accept.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $other
     *
     * @return array<string, mixed>
     */
    private static function intersect(array $schema, array $other): array
    {
        // the nullable flag of OpenAPI 3.0 widens the type next to it
        if (isset($other['type']) && true !== ($other['nullable'] ?? false)) {
            unset($schema['nullable']);
        }

        // OpenAPI 3.0 writes exclusive bounds as boolean flags next to minimum and maximum
        foreach (['minimum' => 'exclusiveMinimum', 'maximum' => 'exclusiveMaximum'] as $bound => $exclusive) {
            if (!isset($schema[$bound], $other[$bound]) || !\is_bool($schema[$exclusive] ?? $other[$exclusive] ?? null)) {
                continue;
            }

            $tighter = 'minimum' === $bound ? $other[$bound] > $schema[$bound] : $other[$bound] < $schema[$bound];

            if ($tighter || ($other[$bound] == $schema[$bound] && ($other[$exclusive] ?? false))) {
                unset($schema[$exclusive]);
                $schema = [...$schema, ...array_intersect_key($other, [$bound => true, $exclusive => true])];
            }

            unset($other[$bound], $other[$exclusive]);
        }

        foreach ($other as $keyword => $value) {
            $schema = match (true) {
                !\array_key_exists($keyword, $schema), $value === $schema[$keyword] => [...$schema, $keyword => $value],
                \in_array($keyword, ['minLength', 'minItems', 'minProperties', 'minimum', 'exclusiveMinimum'], true) => [...$schema, $keyword => max($schema[$keyword], $value)],
                \in_array($keyword, ['maxLength', 'maxItems', 'maxProperties', 'maximum', 'exclusiveMaximum'], true) => [...$schema, $keyword => min($schema[$keyword], $value)],
                'enum' === $keyword && [] !== ($choices = array_values(array_filter($schema['enum'], static fn (mixed $choice): bool => \in_array($choice, $value, true)))) => [...$schema, 'enum' => $choices],
                'items' === $keyword, 'additionalProperties' === $keyword => [...$schema, $keyword => self::intersectSubschemas($schema[$keyword], $value)],
                'properties' === $keyword => [...$schema, 'properties' => self::intersectProperties($schema['properties'], $value)],
                'required' === $keyword => [...$schema, 'required' => array_values(array_unique([...$schema['required'], ...$value]))],
                'type' === $keyword && self::isSubtype((array) $value, (array) $schema['type']) => [...$schema, 'type' => $value],
                'allOf' === $keyword => [...$schema, 'allOf' => [...$schema['allOf'], ...array_filter($value, static fn (mixed $subschema): bool => !\in_array($subschema, $schema['allOf'], true))]],
                default => self::intersect($schema, ['allOf' => [[$keyword => $value]]]),
            };
        }

        return $schema;
    }

    /**
     * @param array<string, mixed>|bool $schema
     * @param array<string, mixed>|bool $other
     *
     * @return array<string, mixed>|bool
     */
    private static function intersectSubschemas(array|bool $schema, array|bool $other): array|bool
    {
        return match (true) {
            true === $schema, false === $other => $other,
            true === $other, false === $schema => $schema,
            default => self::intersect($schema, $other),
        };
    }

    /**
     * @param array<string, array<string, mixed>|bool> $properties
     * @param array<string, array<string, mixed>|bool> $others
     *
     * @return array<string, array<string, mixed>|bool>
     */
    private static function intersectProperties(array $properties, array $others): array
    {
        foreach ($others as $name => $other) {
            $properties[$name] = isset($properties[$name]) ? self::intersectSubschemas($properties[$name], $other) : $other;
        }

        return $properties;
    }

    /**
     * Tells whether every value of the given JSON types also has one of the other JSON types.
     *
     * @param list<string> $types
     * @param list<string> $others
     */
    private static function isSubtype(array $types, array $others): bool
    {
        return !array_diff($types, $others, \in_array('number', $others, true) ? ['integer'] : []);
    }

    private static function isSet(mixed $value): bool
    {
        return null !== $value;
    }

    private static function isNumber(mixed $value): bool
    {
        return \is_int($value) || (\is_float($value) && is_finite($value));
    }
}
