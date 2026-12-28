<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Type;

use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeMismatch;

/**
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 * @author Baptiste Leduc <baptiste.leduc@gmail.com>
 *
 * @template T of Type
 *
 * @extends Type<mixed>
 *
 * @implements CompositeTypeInterface<T>
 */
class UnionType extends Type implements CompositeTypeInterface
{
    /**
     * @var list<T>
     */
    private readonly array $types;

    /**
     * @param list<T> $types
     */
    public function __construct(Type ...$types)
    {
        if (\count($types) < 2) {
            throw new InvalidArgumentException(\sprintf('"%s" expects at least 2 types.', self::class));
        }

        foreach ($types as $type) {
            if ($type instanceof self) {
                throw new InvalidArgumentException(\sprintf('Cannot set "%s" as a "%1$s" part.', self::class));
            }

            if ($type instanceof BuiltinType) {
                if (TypeIdentifier::NULL === $type->getTypeIdentifier() && !is_a(static::class, NullableType::class, allow_string: true)) {
                    throw new InvalidArgumentException(\sprintf('Cannot create union with "null", please use "%s" instead.', NullableType::class));
                }

                if ($type->getTypeIdentifier()->isStandalone()) {
                    throw new InvalidArgumentException(\sprintf('Cannot create union with "%s" standalone type.', $type));
                }
            }
        }

        $types = self::removeDuplicates($types);
        usort($types, static fn (Type $a, Type $b): int => (string) $a <=> (string) $b);
        $this->types = $types;

        $builtinTypesIdentifiers = \array_map(
            static fn (BuiltinType $t): TypeIdentifier => $t->getTypeIdentifier(),
            array_filter($this->types, static fn (Type $t): bool => $t instanceof BuiltinType),
        );

        if ((\in_array(TypeIdentifier::TRUE, $builtinTypesIdentifiers, true) || \in_array(TypeIdentifier::FALSE, $builtinTypesIdentifiers, true)) && \in_array(TypeIdentifier::BOOL, $builtinTypesIdentifiers, true)) {
            throw new InvalidArgumentException('Cannot create union with redundant boolean type.');
        }

        if (\in_array(TypeIdentifier::TRUE, $builtinTypesIdentifiers, true) && \in_array(TypeIdentifier::FALSE, $builtinTypesIdentifiers, true)) {
            throw new InvalidArgumentException('Cannot create union with both "true" and "false", "bool" should be used instead.');
        }

        if (\in_array(TypeIdentifier::OBJECT, $builtinTypesIdentifiers, true) && \count(array_filter($this->types, static fn (Type $t): bool => $t instanceof ObjectType))) {
            throw new InvalidArgumentException('Cannot create union with both "object" and class type.');
        }
    }

    /**
     * @return list<T>
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * @param-immediately-invoked-callable $specification
     */
    public function composedTypesAreSatisfiedBy(callable $specification): bool
    {
        foreach ($this->types as $type) {
            if ($type->isSatisfiedBy($specification)) {
                return true;
            }
        }

        return false;
    }

    public function accepts(mixed $value): bool
    {
        foreach ($this->types as $type) {
            if ($type->accepts($value)) {
                return true;
            }
        }

        return false;
    }

    public function getMismatches(mixed $value): array
    {
        $memberMismatches = null;

        foreach ($this->types as $type) {
            if (!$mismatches = $type->getMismatches($value)) {
                return [];
            }

            // the value is of the same kind as this member, e.g. an array for an array shape, but its contents mismatch
            if (!array_any($mismatches, static fn (TypeMismatch $mismatch): bool => '' === $mismatch->path)) {
                $memberMismatches = null === $memberMismatches ? $mismatches : false;
            }
        }

        return $memberMismatches ?: [new TypeMismatch('', $this, get_debug_type($value))];
    }

    /**
     * @param-immediately-invoked-callable $mapper
     */
    public function map(callable $mapper): Type
    {
        $types = \array_map(static fn (Type $t): Type => $t->map($mapper), $this->types);

        if ($types === $this->types) {
            return $mapper($this);
        }

        // flatten mapped unions first, so that duplicates inside them are removed as well (e.g. "?int|int" must become "?int")
        $types = self::removeDuplicates(array_merge(...\array_map(static fn (Type $t): array => $t instanceof self ? $t->getTypes() : [$t], $types)));

        foreach ($types as $type) {
            if ($type instanceof BuiltinType && TypeIdentifier::MIXED === $type->getTypeIdentifier()) {
                return $mapper($type);
            }
        }

        // "never" adds nothing to a union, "bool" includes "true" and "false", and "object" includes all classes
        $identifiers = \array_map(static fn (Type $t): ?TypeIdentifier => $t instanceof BuiltinType ? $t->getTypeIdentifier() : null, $types);
        $hasBool = \in_array(TypeIdentifier::BOOL, $identifiers, true) || (\in_array(TypeIdentifier::TRUE, $identifiers, true) && \in_array(TypeIdentifier::FALSE, $identifiers, true));
        $hasObject = \in_array(TypeIdentifier::OBJECT, $identifiers, true);

        $types = array_values(array_filter($types, static fn (Type $t): bool => match (true) {
            $t instanceof ObjectType => !$hasObject,
            !$t instanceof BuiltinType => true,
            TypeIdentifier::NEVER === $t->getTypeIdentifier() => 1 === \count($types),
            default => !$hasBool || !$t->getTypeIdentifier()->isBool(),
        }));

        if ($hasBool) {
            $types[] = Type::bool();
        }

        return $mapper(1 === \count($types) ? $types[0] : Type::union(...$types));
    }

    public function __toString(): string
    {
        $string = '';
        $glue = '';

        foreach ($this->types as $t) {
            $string .= $glue.($t instanceof CompositeTypeInterface ? '('.$t.')' : $t);
            $glue = '|';
        }

        return $string;
    }

    /**
     * @template U of Type
     *
     * @param array<U> $types
     *
     * @return list<U>
     */
    private static function removeDuplicates(array $types): array
    {
        $uniqueTypes = [];
        $seenTypes = [];
        foreach ($types as $type) {
            $key = (string) $type;
            // Compare objects structurally so equal instances are deduplicated.
            if (!\in_array($type, $seenTypes[$key] ?? [])) {
                $seenTypes[$key][] = $type;
                $uniqueTypes[] = $type;
            }
        }

        return $uniqueTypes;
    }
}
