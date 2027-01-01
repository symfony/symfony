<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\TypeResolver;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprArrayNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\ParserException;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Exception\LogicException;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\StringRefinement;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\StringRefinementType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeContext\TypeContext;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Resolves type for a given string.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 * @author Baptiste Leduc <baptiste.leduc@gmail.com>
 */
final class StringTypeResolver implements TypeResolverInterface
{
    /**
     * @var array<string, bool>
     */
    private static array $classExistCache = [];

    /**
     * @var array<string, true>
     */
    private array $resolvingExtraTypeAliases = [];

    private readonly Lexer $lexer;
    private readonly TypeParser $parser;
    private readonly bool $canResolveBuiltinNames;

    /**
     * @param array<string, string> $extraTypeAliases
     * @param bool                  $refinements      Whether to keep types more specific than their builtin type, such as "int<0, 100>", "float<0.0, 1.0>", "'draft'" or "non-empty-string"
     */
    public function __construct(
        ?Lexer $lexer = null,
        ?TypeParser $parser = null,
        private readonly array $extraTypeAliases = [],
        private readonly bool $refinements = false,
    ) {
        $this->canResolveBuiltinNames = null === $lexer && null === $parser;

        if (class_exists(ParserConfig::class)) {
            $this->lexer = $lexer ?? new Lexer(new ParserConfig([]));
            $this->parser = $parser ?? new TypeParser($config = new ParserConfig([]), new ConstExprParser($config));
        } else {
            $this->lexer = $lexer ?? new Lexer();
            $this->parser = $parser ?? new TypeParser(new ConstExprParser(true, true), true);
        }
    }

    public function resolve(mixed $subject, ?TypeContext $typeContext = null): Type
    {
        if ($subject instanceof \Stringable) {
            $subject = (string) $subject;
        } elseif (!\is_string($subject)) {
            throw new UnsupportedException(\sprintf('Expected subject to be a "string", "%s" given.', get_debug_type($subject)), $subject);
        }

        if ($this->canResolveBuiltinNames && !\in_array($subject, ['self', 'static', 'parent'], true) && null !== $type = $this->resolveKeyword($subject, $typeContext)) {
            return $type;
        }

        try {
            [$node, $isComplete] = $this->parse($subject);

            // trailing tokens are ignored, so a literal or a range they follow, such as the "0" of "0o9", stands for its builtin type
            $resolver = $isComplete || !$this->refinements ? $this : new self($this->lexer, $this->parser, $this->extraTypeAliases);

            return $resolver->getTypeFromNode($node, $typeContext);
        } catch (\DomainException|ParserException $e) {
            throw new UnsupportedException(\sprintf('Cannot resolve "%s".', $subject), $subject, previous: $e);
        }
    }

    private function getTypeFromNode(TypeNode $node, ?TypeContext $typeContext): Type
    {
        $typeIsCollectionObject = static fn (Type $type): bool => $type instanceof ObjectType && ($type->isIdentifiedBy(\Traversable::class) || $type->isIdentifiedBy(\ArrayAccess::class));

        if ($node instanceof CallableTypeNode) {
            return Type::callable();
        }

        if ($node instanceof ArrayTypeNode) {
            return Type::array($this->getTypeFromNode($node->type, $typeContext));
        }

        if ($node instanceof ArrayShapeNode) {
            $shape = [];
            foreach ($node->items as $item) {
                $shapeItem = [
                    'type' => $this->getTypeFromNode($item->valueType, $typeContext),
                    'optional' => $item->optional,
                ];

                if (null === $item->keyName) {
                    $shape[] = $shapeItem;

                    continue;
                }

                $shape[$item->keyName instanceof ConstExprStringNode ? $item->keyName->value : (string) $item->keyName] = $shapeItem;
            }

            if (\in_array($node->kind, ['list', 'non-empty-list'], true)) {
                $extraValueType = $node->sealed ? null : ($node->unsealedType?->valueType ? $this->getTypeFromNode($node->unsealedType->valueType, $typeContext) : Type::mixed());

                try {
                    return new ArrayShapeType($shape, $extraValueType ? Type::int() : null, $extraValueType, true);
                } catch (InvalidArgumentException $e) {
                    throw new \DomainException($e->getMessage(), previous: $e);
                }
            }

            return Type::arrayShape(
                $shape,
                $node->sealed,
                $node->unsealedType?->keyType ? $this->getTypeFromNode($node->unsealedType->keyType, $typeContext) : null,
                $node->unsealedType?->valueType ? $this->getTypeFromNode($node->unsealedType->valueType, $typeContext) : null,
            );
        }

        if ($node instanceof ObjectShapeNode) {
            $shape = [];
            foreach ($node->items as $item) {
                $shape[$item->keyName instanceof ConstExprStringNode ? $item->keyName->value : (string) $item->keyName] = [
                    'type' => $this->getTypeFromNode($item->valueType, $typeContext),
                    'optional' => $item->optional,
                ];
            }

            return $shape ? Type::objectShape($shape) : Type::object();
        }

        if ($node instanceof ThisTypeNode) {
            if (null === $typeContext) {
                throw new InvalidArgumentException(\sprintf('A "%s" must be provided to resolve "$this".', TypeContext::class));
            }

            return Type::object($typeContext->getCalledClass());
        }

        if ($node instanceof ConstTypeNode) {
            if ($node->constExpr instanceof ConstFetchNode) {
                if (null === $values = $this->resolveConstantValues($node->constExpr, $typeContext)) {
                    return Type::mixed();
                }

                return CollectionType::mergeCollectionValueTypes(\array_map(Type::fromValue(...), $values));
            }

            if ($this->refinements && null !== $type = $this->resolveLiteral($node)) {
                return $type;
            }

            return match (true) {
                $node->constExpr instanceof ConstExprArrayNode => Type::array(),
                $node->constExpr instanceof ConstExprFalseNode => Type::false(),
                $node->constExpr instanceof ConstExprFloatNode => Type::float(),
                $node->constExpr instanceof ConstExprIntegerNode => Type::int(),
                $node->constExpr instanceof ConstExprNullNode => Type::null(),
                $node->constExpr instanceof ConstExprStringNode => Type::string(),
                $node->constExpr instanceof ConstExprTrueNode => Type::true(),
                default => throw new \DomainException(\sprintf('Unhandled "%s" constant expression.', $node->constExpr::class)),
            };
        }

        if ($node instanceof IdentifierTypeNode) {
            $type = $this->resolveKeyword($node->name, $typeContext) ?? $this->resolveCustomIdentifier($node->name, $typeContext);

            if ($typeIsCollectionObject($type)) {
                return Type::collection($type);
            }

            return $type;
        }

        if ($node instanceof NullableTypeNode) {
            $type = $this->getTypeFromNode($node->type, $typeContext);

            try {
                return Type::nullable($type);
            } catch (InvalidArgumentException $e) {
                throw new \DomainException($e->getMessage(), previous: $e);
            }
        }

        if ($node instanceof GenericTypeNode) {
            $type = null;
            $keyword = $node->type instanceof IdentifierTypeNode ? $node->type->name : null;
            if (null !== $keyword && ($lowercase = strtolower($keyword)) !== $keyword && \in_array($lowercase, ['value-of', 'key-of'], true)) {
                try {
                    $type = $this->getTypeFromNode($node->type, $typeContext);
                } catch (\DomainException) {
                    $keyword = $lowercase;
                }
            }

            if ('value-of' === $keyword) {
                $type = $this->getTypeFromNode($node->genericTypes[0], $typeContext);
                if ($type instanceof BackedEnumType) {
                    return $type->getBackingType();
                }

                if ($type instanceof CollectionType) {
                    return $type->getCollectionValueType();
                }

                throw new \DomainException(\sprintf('"%s" is not a valid type for "value-of".', $node->genericTypes[0]));
            }

            if ('key-of' === $keyword) {
                $type = $this->getTypeFromNode($node->genericTypes[0], $typeContext);
                if ($type instanceof CollectionType) {
                    return $type->getCollectionKeyType();
                }

                throw new \DomainException(\sprintf('"%s" is not a valid type for "key-of".', $node->genericTypes[0]));
            }

            $type ??= $this->getTypeFromNode($node->type, $typeContext);

            // handle integer ranges as simple integers, unless refinements are kept
            if ($type->isIdentifiedBy(TypeIdentifier::INT)) {
                return $this->refinements && BuiltinType::class === $type::class ? $this->resolveIntRange($node, $typeContext) : $type;
            }

            // handle float ranges as simple floats, unless refinements are kept
            if ($type->isIdentifiedBy(TypeIdentifier::FLOAT)) {
                return $this->refinements && BuiltinType::class === $type::class ? $this->resolveFloatRange($node, $typeContext) : $type;
            }

            $variableTypes = \array_map(fn (TypeNode $t): Type => $this->getTypeFromNode($t, $typeContext), $node->genericTypes);

            if ($type instanceof StringRefinementType && $type->getRefinement()->isClassLike() && 1 === \count($variableTypes) && $variableTypes[0] instanceof ObjectType) {
                return Type::classString($type->getRefinement(), $variableTypes[0]);
            }

            if ($type instanceof CollectionType) {
                $asList = $type->isList();
                $keyType = $type->getCollectionKeyType();
                $type = $type->getWrappedType();

                if ($type instanceof GenericType) {
                    $type = $type->getWrappedType();
                }

                if (1 === \count($variableTypes)) {
                    return new CollectionType(Type::generic($type, $keyType, $variableTypes[0]), $asList);
                } elseif (2 === \count($variableTypes)) {
                    if ($asList) {
                        throw new \DomainException(\sprintf('"%s" type cannot have a key type defined.', $node->type));
                    }

                    return Type::collection($type, $variableTypes[1], $variableTypes[0], $asList);
                }
            }

            if ($typeIsCollectionObject($type)) {
                if ($type->isIdentifiedBy(\Generator::class)) {
                    // the types after the key and the value are the ones that are sent and returned
                    $variableTypes = \array_slice($variableTypes, 0, 2);
                }

                return match (\count($variableTypes)) {
                    1 => Type::collection($type, $variableTypes[0]),
                    2 => Type::collection($type, $variableTypes[1], $variableTypes[0]),
                    default => Type::collection($type),
                };
            }

            if ($type instanceof BuiltinType && TypeIdentifier::ARRAY !== $type->getTypeIdentifier() && TypeIdentifier::ITERABLE !== $type->getTypeIdentifier()) {
                return $type;
            }

            return Type::generic($type, ...$variableTypes);
        }

        if ($node instanceof ConditionalTypeForParameterNode || $node instanceof ConditionalTypeNode) {
            // The condition is not evaluated here, so either branch can be returned.
            $node = new UnionTypeNode([$node->if, $node->else]);
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            $seen = [];
            $identifiers = [];

            foreach ($node->types as $nodeType) {
                $type = $this->getTypeFromNode($nodeType, $typeContext);

                if ($type instanceof BuiltinType && TypeIdentifier::MIXED === $type->getTypeIdentifier()) {
                    return Type::mixed();
                }

                foreach ($type instanceof UnionType ? $type->getTypes() : [$type] as $t) {
                    // "int|positive-int" and "'a'|'b'" mean "int" and "string" when refinements are not kept
                    // compare by string first, as a loose comparison finds "'10'" and "'1e1'" equal
                    if (\in_array($t, $seen[(string) $t] ?? [])) {
                        continue;
                    }

                    $seen[(string) $t][] = $t;
                    $types[] = $t;

                    if (BuiltinType::class === $t::class) {
                        $identifiers[$t->getTypeIdentifier()->value] = true;
                    }
                }
            }

            // "1|int" and "positive-int|int" mean "int"
            $types = array_values(array_filter($types, static fn (Type $t): bool => !$t instanceof BuiltinType || BuiltinType::class === $t::class || !isset($identifiers[$t->getTypeIdentifier()->value])));

            // "true|false" and "bool|true" mean "bool", "object|Foo" means "object"
            if (isset($identifiers['bool']) || isset($identifiers['true'], $identifiers['false'])) {
                $types = [Type::bool(), ...array_filter($types, static fn (Type $t): bool => !$t instanceof BuiltinType || !$t->getTypeIdentifier()->isBool())];
            }

            if (isset($identifiers['object'])) {
                $types = array_values(array_filter($types, static fn (Type $t): bool => !$t instanceof ObjectType));
            }

            try {
                return 1 === \count($types) ? $types[0] : Type::union(...$types);
            } catch (InvalidArgumentException $e) {
                throw new \DomainException($e->getMessage(), previous: $e);
            }
        }

        if ($node instanceof IntersectionTypeNode) {
            $types = [];

            foreach ($node->types as $nodeType) {
                $type = $this->getTypeFromNode($nodeType, $typeContext);

                if (!\in_array($type, $types)) {
                    $types[] = $type;
                }
            }

            if (1 === \count($types)) {
                return $types[0];
            }

            $shapes = array_filter($types, static fn (Type $t): bool => $t instanceof ArrayShapeType);

            if (\count($shapes) === \count($types)) {
                return $this->mergeArrayShapes($types);
            }

            try {
                return Type::intersection(...$types);
            } catch (InvalidArgumentException $e) {
                throw new \DomainException($e->getMessage(), previous: $e);
            }
        }

        throw new \DomainException(\sprintf('Unhandled "%s" node.', $node::class));
    }

    private function resolveKeyword(string $identifier, ?TypeContext $typeContext): ?Type
    {
        if ($this->refinements && null !== $type = $this->resolveRefinedIdentifier($identifier)) {
            return $type;
        }

        return $this->resolveBuiltinIdentifier($identifier, $typeContext);
    }

    private function resolveRefinedIdentifier(string $identifier): ?Type
    {
        return match ($identifier) {
            'positive-int' => Type::intRange(1),
            'negative-int' => Type::intRange(null, -1),
            'non-positive-int' => Type::intRange(null, 0),
            'non-negative-int' => Type::intRange(0),
            'non-zero-int' => Type::union(Type::intRange(null, -1), Type::intRange(1)),
            'positive-float' => Type::floatRange(5.0E-324),
            'negative-float' => Type::floatRange(null, -5.0E-324),
            'non-positive-float' => Type::floatRange(null, 0.0),
            'non-negative-float' => Type::floatRange(0.0),
            'finite-float' => Type::floatRange(-\PHP_FLOAT_MAX, \PHP_FLOAT_MAX),
            default => null !== ($refinement = StringRefinement::tryFrom($identifier)) ? Type::stringRefinement($refinement) : null,
        };
    }

    /**
     * Resolves malformed literals, such as "09", to null, so that they fall back to their builtin type.
     */
    private function resolveLiteral(ConstTypeNode $node): ?Type
    {
        $expr = $node->constExpr;

        if ($expr instanceof ConstExprIntegerNode) {
            return null !== ($value = self::parseInteger($expr->value)) ? Type::literal($value) : null;
        }

        if ($expr instanceof ConstExprFloatNode) {
            return is_finite($value = (float) str_replace('_', '', $expr->value)) ? Type::literal($value) : null;
        }

        if ($expr instanceof ConstExprStringNode) {
            return Type::literal($expr->value);
        }

        return null;
    }

    /**
     * Resolves malformed ranges, such as "int<0>" or "int<5, 1>", to "int", as they would be without refinements.
     */
    private function resolveIntRange(GenericTypeNode $node, ?TypeContext $typeContext): Type
    {
        if (2 !== \count($node->genericTypes)) {
            return Type::int();
        }

        $min = $this->resolveIntRangeBound($node->genericTypes[0], 'min', $typeContext);
        $max = $this->resolveIntRangeBound($node->genericTypes[1], 'max', $typeContext);

        if (false === $min || false === $max || (null !== $min && null !== $max && $min > $max)) {
            return Type::int();
        }

        // "int<min, max>" is "int"
        if ((null === $min || \PHP_INT_MIN === $min) && (null === $max || \PHP_INT_MAX === $max)) {
            return Type::int();
        }

        return Type::intRange($min, $max);
    }

    /**
     * @param 'min'|'max' $side
     *
     * @return int|false|null null for an open end, false for an invalid bound
     */
    private function resolveIntRangeBound(TypeNode $node, string $side, ?TypeContext $typeContext): int|false|null
    {
        $bound = $this->resolveRangeBound($node, $side, $typeContext);

        return null === $bound || \is_int($bound) ? $bound : false;
    }

    /**
     * Resolves malformed ranges, such as "float<0.0>" or "float<1.0, 0.5>", to "float", as they would be without refinements.
     */
    private function resolveFloatRange(GenericTypeNode $node, ?TypeContext $typeContext): Type
    {
        if (2 !== \count($node->genericTypes)) {
            return Type::float();
        }

        $min = $this->resolveFloatRangeBound($node->genericTypes[0], 'min', $typeContext);
        $max = $this->resolveFloatRangeBound($node->genericTypes[1], 'max', $typeContext);

        if (false === $min || false === $max || (null !== $min && null !== $max && $min > $max)) {
            return Type::float();
        }

        return Type::floatRange($min, $max);
    }

    /**
     * An infinite bound is an open end on its own side, and invalid on the other.
     *
     * @param 'min'|'max' $side
     *
     * @return float|false|null null for an open end, false for an invalid bound
     */
    private function resolveFloatRangeBound(TypeNode $node, string $side, ?TypeContext $typeContext): float|false|null
    {
        $bound = $this->resolveRangeBound($node, $side, $typeContext);

        return match (true) {
            null === $bound, false === $bound => $bound,
            \is_int($bound) => (float) $bound,
            is_nan($bound) => false,
            ('min' === $side ? -\INF : \INF) === $bound => null,
            is_infinite($bound) => false,
            default => $bound,
        };
    }

    /**
     * @param 'min'|'max' $side
     *
     * @return int|float|false|null null for an open end, false for an invalid bound
     */
    private function resolveRangeBound(TypeNode $node, string $side, ?TypeContext $typeContext): int|float|false|null
    {
        if ($node instanceof IdentifierTypeNode) {
            if ($side === $node->name) {
                return null;
            }

            // a global constant, such as "PHP_INT_MAX"
            return \defined($node->name) && (\is_int($value = \constant($node->name)) || \is_float($value)) ? $value : false;
        }

        if (!$node instanceof ConstTypeNode) {
            return false;
        }

        if ($node->constExpr instanceof ConstExprIntegerNode) {
            return self::parseNumber($node->constExpr->value) ?? false;
        }

        if ($node->constExpr instanceof ConstExprFloatNode) {
            // a literal beyond the float range, such as "1e400", is infinite, and so an open end like "INF"
            return (float) str_replace('_', '', $node->constExpr->value);
        }

        if (!$node->constExpr instanceof ConstFetchNode || str_contains($node->constExpr->name, '*')) {
            return false;
        }

        if (null === $typeContext && \in_array(strtolower($node->constExpr->className), ['self', 'static', 'parent'], true)) {
            return false;
        }

        try {
            $values = $this->resolveConstantValues($node->constExpr, $typeContext);
        } catch (\DomainException) {
            return false;
        }

        return null !== $values && (\is_int($values[0]) || \is_float($values[0])) ? $values[0] : false;
    }

    /**
     * Resolves the values of the class constants a constant fetch such as "Foo::BAR" or "Foo::BAR_*" names.
     *
     * @return non-empty-list<mixed>|null null if the class does not exist
     */
    private function resolveConstantValues(ConstFetchNode $node, ?TypeContext $typeContext): ?array
    {
        $classKeyword = strtolower($node->className);

        if (null === $typeContext && \in_array($classKeyword, ['self', 'static', 'parent'], true)) {
            throw new InvalidArgumentException(\sprintf('A "%s" must be provided to resolve "%s".', TypeContext::class, $classKeyword));
        }

        $className = match ($classKeyword) {
            'self' => $typeContext->getDeclaringClass(),
            'static' => $typeContext->getCalledClass(),
            'parent' => $typeContext->getParentClass(),
            default => null,
        };

        if (null === $className) {
            $classType = $this->resolveCustomIdentifier($node->className, $typeContext);
            if (!$classType instanceof ObjectType) {
                return null;
            }

            $className = $classType->getClassName();
        }

        if (!class_exists($className) && !interface_exists($className)) {
            return null;
        }

        $values = [];

        foreach ((new \ReflectionClass($className))->getReflectionConstants() as $const) {
            if (preg_match('/^'.str_replace('\*', '.*', preg_quote($node->name, '/')).'$/', $const->getName())) {
                $values[] = $const->getValue();
            }
        }

        if (!$values) {
            throw new \DomainException(\sprintf('No "%s" constant found in "%s".', $node->name, $className));
        }

        return $values;
    }

    /**
     * Parses a PHP integer literal, such as "-42", "0x1A", "0o17" or "1_000", or returns null if it is malformed or overflows.
     */
    private static function parseInteger(string $literal): ?int
    {
        return \is_int($value = self::parseNumber($literal)) ? $value : null;
    }

    /**
     * Parses a PHP integer literal, which is a float when it overflows, as in PHP, or returns null if it is malformed.
     */
    private static function parseNumber(string $literal): int|float|null
    {
        $literal = str_replace('_', '', $literal);
        $sign = '';

        if ('' !== $literal && \in_array($literal[0], ['-', '+'], true)) {
            $sign = '-' === $literal[0] ? '-' : '';
            $literal = substr($literal, 1);
        }

        $value = match (true) {
            (bool) preg_match('/^0x([0-9a-f]+)$/i', $literal, $m) => hexdec($m[1]),
            (bool) preg_match('/^0b([01]+)$/i', $literal, $m) => bindec($m[1]),
            (bool) preg_match('/^0o?([0-7]+)$/i', $literal, $m) => octdec($m[1]),
            default => null,
        };

        // a leading "0" makes an octal number only if all its digits are octal, so "09" is "9", as phpdoc-parser 2.4.2+ reads it
        if (null === $value && preg_match('/^[0-9]+$/', $literal)) {
            $literal = $sign.(ltrim($literal, '0') ?: '0');

            // the sign is parsed along, as the magnitude of PHP_INT_MIN does not fit in an integer on its own
            return false !== ($value = filter_var($literal, \FILTER_VALIDATE_INT)) ? $value : (float) $literal;
        }

        if (null === $value) {
            return null;
        }

        return '-' === $sign ? -$value : $value;
    }

    private function resolveBuiltinIdentifier(string $identifier, ?TypeContext $typeContext): ?Type
    {
        return match ($identifier) {
            'bool', 'boolean' => Type::bool(),
            'true' => Type::true(),
            'false' => Type::false(),
            'int', 'integer', 'positive-int', 'negative-int', 'non-positive-int', 'non-negative-int', 'non-zero-int', 'int-mask', 'int-mask-of' => Type::int(),
            'float', 'double', 'positive-float', 'negative-float', 'non-positive-float', 'non-negative-float', 'finite-float' => Type::float(),
            'string' => Type::string(),
            'resource', 'open-resource', 'closed-resource' => Type::resource(),
            'object', 'callable-object' => Type::object(),
            'callable', 'pure-callable' => Type::callable(),
            'pure-closure', 'static-closure', 'static-pure-closure' => Type::object(\Closure::class),
            'array', 'non-empty-array', 'associative-array', 'callable-array' => Type::array(),
            'list', 'non-empty-list' => Type::list(),
            'iterable' => Type::iterable(),
            'mixed', 'non-empty-mixed', 'empty' => Type::mixed(),
            'null' => Type::null(),
            'array-key' => Type::arrayKey(),
            'scalar', 'non-empty-scalar', 'empty-scalar' => Type::union(Type::int(), Type::float(), Type::string(), Type::bool()),
            'number' => Type::union(Type::int(), Type::float()),
            'numeric' => Type::union(Type::int(), Type::float(), Type::string()),
            'self' => $typeContext ? Type::object($typeContext->getDeclaringClass()) : throw new InvalidArgumentException(\sprintf('A "%s" must be provided to resolve "self".', TypeContext::class)),
            'static' => $typeContext ? Type::object($typeContext->getCalledClass()) : throw new InvalidArgumentException(\sprintf('A "%s" must be provided to resolve "static".', TypeContext::class)),
            'parent' => $typeContext ? Type::object($typeContext->getParentClass()) : throw new InvalidArgumentException(\sprintf('A "%s" must be provided to resolve "parent".', TypeContext::class)),
            'void' => Type::void(),
            'never', 'never-return', 'never-returns', 'no-return', 'noreturn' => Type::never(),
            default => null !== StringRefinement::tryFrom($identifier) ? Type::string() : null,
        };
    }

    private function resolveCustomIdentifier(string $identifier, ?TypeContext $typeContext): Type
    {
        $className = $typeContext ? $typeContext->normalize($identifier) : ltrim($identifier, '\\');

        if (!isset(self::$classExistCache[$className])) {
            self::$classExistCache[$className] = false;

            if (class_exists($className) || interface_exists($className)) {
                self::$classExistCache[$className] = true;
            } else {
                try {
                    new \ReflectionClass($className);
                    self::$classExistCache[$className] = true;
                } catch (\Throwable) {
                }
            }
        }

        if (self::$classExistCache[$className]) {
            if (is_subclass_of($className, \UnitEnum::class) && !interface_exists($className)) {
                return Type::enum($className);
            }

            return Type::object($className);
        }

        if (null !== $type = $typeContext?->inheritedTemplateTypes[$identifier] ?? null) {
            return $type;
        }

        if (isset($typeContext?->templates[$identifier])) {
            return Type::template($identifier, $typeContext->templates[$identifier]);
        }

        if (isset($typeContext?->typeAliases[$identifier])) {
            return $typeContext->typeAliases[$identifier];
        }

        if (isset($this->extraTypeAliases[$identifier])) {
            if (isset($this->resolvingExtraTypeAliases[$identifier])) {
                throw new LogicException(\sprintf('Cannot resolve "%s" type alias as it is recursive.', $identifier));
            }

            $this->resolvingExtraTypeAliases[$identifier] = true;

            try {
                return $this->resolve($this->extraTypeAliases[$identifier]);
            } finally {
                unset($this->resolvingExtraTypeAliases[$identifier]);
            }
        }

        if (($keyword = strtolower($identifier)) !== $identifier && null !== $type = $this->resolveKeyword($keyword, $typeContext)) {
            return $type;
        }

        throw new \DomainException(\sprintf('Unhandled "%s" identifier.', $identifier));
    }

    /**
     * @return array{TypeNode, bool} The node, and whether it spans the whole subject
     */
    private function parse(string $subject): array
    {
        $lexerTokens = $this->lexer->tokenize($subject);
        $tokens = new TokenIterator($lexerTokens);
        $node = $this->parser->parse($tokens);

        while ($tokens->tryConsumeTokenType(Lexer::TOKEN_PHPDOC_EOL)) {
        }

        $i = $tokens->currentTokenIndex();
        if (Lexer::TOKEN_OPEN_CURLY_BRACKET === ($lexerTokens[$i][Lexer::TYPE_OFFSET] ?? null)) {
            while (\in_array($lexerTokens[--$i][Lexer::TYPE_OFFSET] ?? null, [Lexer::TOKEN_HORIZONTAL_WS, Lexer::TOKEN_PHPDOC_EOL], true)) {
            }

            $value = $lexerTokens[$i][Lexer::VALUE_OFFSET] ?? '';
            if (($keyword = strtolower($value)) !== $value && \in_array($keyword, ['array', 'list', 'non-empty-array', 'non-empty-list'], true)) {
                throw new \DomainException(\sprintf('Use "%s{...}" instead of "%s{...}" for shape types.', $keyword, $value));
            }
        }

        return [$node, $tokens->isCurrentTokenType(Lexer::TOKEN_END)];
    }

    /**
     * @param list<ArrayShapeType> $types
     */
    private function mergeArrayShapes(array $types): ArrayShapeType
    {
        $shape = [];
        $extraKeyType = $types[0]->getExtraKeyType();
        $extraValueType = $types[0]->getExtraValueType();
        $isList = false;

        foreach ($types as $type) {
            if ((string) $extraKeyType !== (string) $type->getExtraKeyType() || (string) $extraValueType !== (string) $type->getExtraValueType()) {
                throw new \DomainException(\sprintf('Cannot merge "%s" and "%s".', $types[0], $type));
            }

            $isList = $isList || $type->isList();

            foreach ($type->getShape() as $key => $item) {
                if (isset($shape[$key]) && (string) $shape[$key]['type'] !== (string) $item['type']) {
                    throw new \DomainException(\sprintf('Cannot merge array shapes that declare the "%s" key with different types.', $key));
                }

                $shape[$key] = ['type' => $item['type'], 'optional' => $item['optional'] && ($shape[$key]['optional'] ?? true)];
            }
        }

        return new ArrayShapeType($shape, $extraKeyType, $extraValueType, $isList);
    }
}
