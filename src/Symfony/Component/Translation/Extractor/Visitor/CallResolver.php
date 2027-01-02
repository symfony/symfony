<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Extractor\Visitor;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;

/**
 * Annotates method calls with a closure returning the expressions returned by the called methods.
 *
 * The "name" and "value" properties are annotated with a closure returning the names or the values of the enum cases they can be read from.
 * In a "match" expression on the enum, these are the cases that reach the arm.
 *
 * The called methods are found using reflection, when the class of the object they are called on is known: "$this", "self", "static", typed parameters and properties, instantiations, enum cases and methods declaring their return type.
 * Resolving them is deferred until the returned values are actually needed.
 *
 * Variables must have been annotated by the VariableResolver beforehand.
 *
 * @internal
 */
final class CallResolver extends NodeVisitorAbstract
{
    public const RETURNED_VALUES = 'returnedValues';
    public const ENUM_VALUES = 'enumValues';

    private const RETURNED_EXPRESSIONS = 'returnedExpressions';

    private NodeFinder $finder;

    /**
     * @var list<string|null>
     */
    private array $classes;

    /**
     * @var list<list<Node\Expr>>
     */
    private array $returns;

    /**
     * @var list<Node\Expr\Match_>
     */
    private array $matches;

    /**
     * @var list<Node\MatchArm> The arms being traversed, indexed like the "match" expressions they belong to
     */
    private array $matchArms;

    /**
     * @var \WeakMap<Node\Expr\Variable, list<string>>
     */
    private \WeakMap $variableClassNames;

    /**
     * @param \Closure(string): Node[] $parse Returns the annotated nodes of a file, or none when the methods it declares must not be resolved
     */
    public function __construct(
        private \Closure $parse,
    ) {
        $this->finder = new NodeFinder();
        $this->variableClassNames = new \WeakMap();
    }

    public function beforeTraverse(array $nodes): ?array
    {
        $this->classes = [];
        $this->returns = [];
        $this->matches = [];
        $this->matchArms = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = $node->namespacedName?->toString();
        } elseif ($node instanceof Node\FunctionLike) {
            $this->returns[] = [];
        } elseif ($node instanceof Node\Expr\Match_) {
            $this->matches[] = $node;
        } elseif ($node instanceof Node\MatchArm) {
            $this->matchArms[] = $node;
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
        } elseif ($node instanceof Node\FunctionLike) {
            $node->setAttribute(self::RETURNED_EXPRESSIONS, array_pop($this->returns));
        } elseif ($node instanceof Node\Expr\Match_) {
            array_pop($this->matches);
        } elseif ($node instanceof Node\MatchArm) {
            array_pop($this->matchArms);
        } elseif ($node instanceof Node\Stmt\Return_ && null !== $node->expr && $this->returns) {
            $this->returns[array_key_last($this->returns)][] = $node->expr;
        } elseif ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            $class = end($this->classes) ?: null;
            $node->setAttribute(self::RETURNED_VALUES, fn (): array => $this->getReturnedValues($node, $class));
        } elseif (($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch) && $node->name instanceof Node\Identifier && \in_array($property = $node->name->name, ['name', 'value'], true)) {
            $class = end($this->classes) ?: null;
            [$match, $arm] = $this->getMatchOn($node->var);
            $node->setAttribute(self::ENUM_VALUES, fn (): array => $this->getEnumValues($node->var, $property, $class, $match, $arm));
        }

        return null;
    }

    /**
     * @param string|null $class The class the call is made from
     *
     * @return list<Node\Expr>
     */
    private function getReturnedValues(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, ?string $class): array
    {
        $values = [];

        foreach ($this->getMethods($node, $class) as $method) {
            if (false === $file = $method->getFileName()) {
                continue;
            }

            $methodNode = $this->finder->findFirst(($this->parse)($file), static fn (Node $child) => $child instanceof Node\Stmt\ClassMethod
                && $child->getEndLine() === $method->getEndLine()
                && $child->name->toLowerString() === strtolower($method->name)
            );

            $values[] = $methodNode?->getAttribute(self::RETURNED_EXPRESSIONS) ?? [];
        }

        return array_merge(...$values);
    }

    /**
     * @return array<string, \ReflectionMethod> The called methods, indexed by the class they are called on
     */
    private function getMethods(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, ?string $class): array
    {
        if (!$node->name instanceof Node\Identifier) {
            return [];
        }

        $methods = [];

        foreach ($this->getClassNames($node instanceof Node\Expr\StaticCall ? $node->class : $node->var, $class) as $className) {
            try {
                $methods[$className] = new \ReflectionMethod($className, $node->name->toString());
            } catch (\ReflectionException) {
            }
        }

        return $methods;
    }

    /**
     * @return list<string> The classes of the objects the node may evaluate to
     */
    private function getClassNames(Node $node, ?string $class): array
    {
        if ($node instanceof Node\Name) {
            return match ($node->toLowerString()) {
                'self', 'static' => null !== $class ? [$class] : [],
                'parent' => null !== $class && class_exists($class) && ($parent = get_parent_class($class)) ? [$parent] : [],
                default => [$node->toString()],
            };
        }

        if ($node instanceof Node\NullableType) {
            return $this->getClassNames($node->type, $class);
        }

        if ($node instanceof Node\UnionType) {
            $typeClassNames = [];
            foreach ($node->types as $type) {
                $typeClassNames[] = $this->getClassNames($type, $class);
            }

            return array_merge(...$typeClassNames);
        }

        if ($node instanceof Node\Param) {
            return null !== $node->type ? $this->getClassNames($node->type, $class) : [];
        }

        if ($node instanceof Node\Expr\Variable) {
            if ('this' === $node->name) {
                return null !== $class ? [$class] : [];
            }

            if (null !== $classNames = $this->variableClassNames[$node] ?? null) {
                return $classNames;
            }

            $valueClassNames = [];
            foreach ($node->getAttribute(VariableResolver::ASSIGNED_VALUES, []) as $value) {
                $valueClassNames[] = $this->getClassNames($value, $class);
            }

            return $this->variableClassNames[$node] = array_values(array_unique(array_merge(...$valueClassNames)));
        }

        if ($node instanceof Node\Expr\New_) {
            return $node->class instanceof Node\Name ? $this->getClassNames($node->class, $class) : [];
        }

        $classNames = [];

        if ($node instanceof Node\Expr\ClassConstFetch) {
            foreach ($this->getEnumCases($node, $class) as $case) {
                $classNames[] = $case::class;
            }
        } elseif ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            foreach ($this->getMethods($node, $class) as $className => $method) {
                $classNames[] = $this->getTypeNames($method->getReturnType(), $method->class, $className);
            }

            $classNames = array_merge(...$classNames);
        } elseif (($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch) && $node->name instanceof Node\Identifier) {
            foreach ($this->getClassNames($node->var, $class) as $className) {
                try {
                    $property = new \ReflectionProperty($className, $node->name->toString());
                } catch (\ReflectionException) {
                    continue;
                }

                $classNames[] = $this->getTypeNames($property->getType(), $property->class, $className);
            }

            $classNames = array_merge(...$classNames);
        }

        return $classNames;
    }

    /**
     * @param string $self   The class declaring the type
     * @param string $static The class the type is read from
     *
     * @return list<string>
     */
    private function getTypeNames(?\ReflectionType $type, string $self, string $static): array
    {
        if ($type instanceof \ReflectionUnionType) {
            return array_merge(...\array_map(fn (\ReflectionType $type) => $this->getTypeNames($type, $self, $static), $type->getTypes()));
        }

        if (!$type instanceof \ReflectionNamedType) {
            return [];
        }

        return match ($type->getName()) {
            'self' => [$self],
            'static' => [$static],
            default => $type->isBuiltin() ? [] : [$type->getName()],
        };
    }

    /**
     * @return array{Node\Expr\Match_, Node\MatchArm}|array{null, null} The closest "match" expression on the variable, and its arm being traversed
     */
    private function getMatchOn(Node\Expr $variable): array
    {
        foreach (array_reverse($this->matchArms, true) as $i => $arm) {
            $subject = $this->matches[$i]->cond;

            if ($variable instanceof Node\Expr\Variable && $subject instanceof Node\Expr\Variable && $variable->name === $subject->name
                && $variable->getAttribute(VariableResolver::ASSIGNED_VALUES) === $subject->getAttribute(VariableResolver::ASSIGNED_VALUES)
            ) {
                return [$this->matches[$i], $arm];
            }
        }

        return [null, null];
    }

    /**
     * @param string|null $class The class the property is read from
     *
     * @return list<string>
     */
    private function getEnumValues(Node\Expr $enum, string $property, ?string $class, ?Node\Expr\Match_ $match, ?Node\MatchArm $arm): array
    {
        $values = [];

        foreach ($this->getEnumCases($enum, $class) as $case) {
            if ($match && !$this->isMatched($case, $match, $arm, $class)) {
                continue;
            }

            if ('name' === $property) {
                $values[] = $case->name;
            } elseif ($case instanceof \BackedEnum) {
                $values[] = (string) $case->value;
            }
        }

        return $values;
    }

    /**
     * @return bool Whether the case may reach the arm, the default one getting the cases that the others don't list
     */
    private function isMatched(\UnitEnum $case, Node\Expr\Match_ $match, Node\MatchArm $arm, ?string $class): bool
    {
        foreach ($arm->conds ?? [] as $condition) {
            if (!$condition instanceof Node\Expr\ClassConstFetch || \in_array($case, $this->getEnumCases($condition, $class), true)) {
                return true;
            }
        }

        foreach ($arm->conds ? [] : $match->arms as $otherArm) {
            foreach ($otherArm->conds ?? [] as $condition) {
                if ($condition instanceof Node\Expr\ClassConstFetch && \in_array($case, $this->getEnumCases($condition, $class), true)) {
                    return false;
                }
            }
        }

        return !$arm->conds;
    }

    /**
     * @return list<\UnitEnum> The enum cases the node may evaluate to
     */
    private function getEnumCases(Node $node, ?string $class): array
    {
        $cases = [];

        if (!$node instanceof Node\Expr\ClassConstFetch) {
            foreach ($this->getClassNames($node, $class) as $className) {
                try {
                    $cases[] = enum_exists($className) ? $className::cases() : [];
                } catch (\Error) {
                    // the class cannot be loaded, e.g. because its parent is missing
                }
            }

            return array_merge(...$cases);
        }

        if (!$node->name instanceof Node\Identifier) {
            return [];
        }

        foreach ($this->getClassNames($node->class, $class) as $className) {
            try {
                $case = (new \ReflectionClassConstant($className, $node->name->toString()))->getValue();
            } catch (\ReflectionException) {
                continue;
            }

            if ($case instanceof \UnitEnum) {
                $cases[] = $case;
            }
        }

        return $cases;
    }
}
