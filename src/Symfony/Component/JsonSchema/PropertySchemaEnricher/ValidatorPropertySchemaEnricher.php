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
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\DivisibleBy;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\Hostname;
use Symfony\Component\Validator\Constraints\Ip;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Time;
use Symfony\Component\Validator\Constraints\Ulid;
use Symfony\Component\Validator\Constraints\Unique;
use Symfony\Component\Validator\Constraints\Url;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;

/**
 * Translates the validator constraints of a property into JSON Schema keywords.
 *
 * @experimental
 */
final class ValidatorPropertySchemaEnricher implements PropertySchemaEnricherInterface
{
    public function __construct(
        private readonly MetadataFactoryInterface $metadataFactory,
    ) {
    }

    public function enrich(PropertySchema $property, Configuration $config, SchemaDocument $document): PropertySchema
    {
        if (!$this->metadataFactory->hasMetadataFor($property->class) || !($metadata = $this->metadataFactory->getMetadataFor($property->class)) instanceof ClassMetadataInterface) {
            return $property;
        }

        $constraints = $this->getConstraints($metadata, $property->property, $this->getGroups($metadata, $config));
        $rejectsNull = array_any($constraints, static fn (Constraint $constraint): bool => ($constraint instanceof NotBlank && !$constraint->allowNull) || $constraint instanceof NotNull);
        $rejectsEmptyString = array_any($constraints, static fn (Constraint $constraint): bool => ($constraint instanceof NotBlank || ($constraint instanceof Length && 0 < $constraint->min)) && null === $constraint->normalizer);
        $schema = $base = $rejectsNull ? DialectKeywords::withoutNull($property->schema) : $property->schema;

        foreach ($constraints as $constraint) {
            $schema = self::intersect($schema, $this->apply($constraint, $base, $config->dialect, $property->type, $rejectsEmptyString));
        }

        return $property->withSchema($schema)->withRequired($property->required || $rejectsNull);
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
     *
     * @return array<string, mixed>
     */
    private function apply(Constraint $constraint, array $schema, Dialect $dialect, ?Type $type, bool $rejectsEmptyString): array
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
            $constraint instanceof Email => self::format($schema, 'email', $dialect, $rejectsEmptyString),
            $constraint instanceof Url => self::format($schema, $constraint->relativeProtocol ? 'uri-reference' : 'uri', $dialect, $rejectsEmptyString),
            $constraint instanceof Uuid => self::format($schema, 'uuid', $dialect, $rejectsEmptyString),
            $constraint instanceof Ulid => self::format($schema, 'ulid', $dialect, $rejectsEmptyString),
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
            $constraint instanceof Time => [...$schema, 'pattern' => $constraint->withSeconds ? '^(\\d{2}:\\d{2}:\\d{2})?$' : '^(\\d{2}:\\d{2})?$'],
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
     * Combines two schemas into one that accepts only the values that both of them accept.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $other
     *
     * @return array<string, mixed>
     */
    private static function intersect(array $schema, array $other): array
    {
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
                'items' === $keyword, 'additionalProperties' === $keyword => [...$schema, $keyword => match (true) {
                    true === $schema[$keyword], false === $value => $value,
                    true === $value, false === $schema[$keyword] => $schema[$keyword],
                    default => self::intersect($schema[$keyword], $value),
                }],
                'allOf' === $keyword => [...$schema, 'allOf' => [...$schema['allOf'], ...array_filter($value, static fn (mixed $subschema): bool => !\in_array($subschema, $schema['allOf'], true))]],
                default => self::intersect($schema, ['allOf' => [[$keyword => $value]]]),
            };
        }

        return $schema;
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
