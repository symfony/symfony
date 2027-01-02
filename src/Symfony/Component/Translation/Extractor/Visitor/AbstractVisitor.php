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
use Symfony\Component\Translation\MessageCatalogue;

/**
 * @author Mathieu Santostefano <msantostefano@protonmail.com>
 */
abstract class AbstractVisitor
{
    private const MAX_STRING_VALUES = 256;

    private MessageCatalogue $catalogue;
    private \SplFileInfo $file;
    private string $messagePrefix;
    /** @var \WeakMap<Node\Expr, list<string>> */
    private \WeakMap $resolvedValues;

    public function initialize(MessageCatalogue $catalogue, \SplFileInfo $file, string $messagePrefix): void
    {
        $this->catalogue = $catalogue;
        $this->file = $file;
        $this->messagePrefix = $messagePrefix;
        $this->resolvedValues = new \WeakMap();
    }

    protected function addMessageToCatalogue(string $message, ?string $domain, int $line): void
    {
        if ('' === $message) {
            return;
        }

        $domain ??= 'messages';
        $this->catalogue->set($message, $this->messagePrefix.$message, $domain);
        $metadata = $this->catalogue->getMetadata($message, $domain) ?? [];
        $normalizedFilename = preg_replace('{[\\\\/]+}', '/', $this->file);
        $metadata['sources'][] = $normalizedFilename.':'.$line;
        $this->catalogue->setMetadata($message, $metadata, $domain);
    }

    protected function getStringArguments(Node\Expr\CallLike|Node\Attribute|Node\Expr\New_ $node, int|string $index, bool $indexIsRegex = false): array
    {
        if (\is_string($index)) {
            return $this->getStringNamedArguments($node, $index, $indexIsRegex);
        }

        $args = $node instanceof Node\Expr\CallLike ? $node->getRawArgs() : $node->args;

        if (!($arg = $args[$index] ?? null) instanceof Node\Arg) {
            return [];
        }

        return array_values(array_unique($this->getStringValues($arg->value)));
    }

    protected function hasNodeNamedArguments(Node\Expr\CallLike|Node\Attribute|Node\Expr\New_ $node): bool
    {
        $args = $node instanceof Node\Expr\CallLike ? $node->getRawArgs() : $node->args;

        foreach ($args as $arg) {
            if ($arg instanceof Node\Arg && null !== $arg->name) {
                return true;
            }
        }

        return false;
    }

    protected function nodeFirstNamedArgumentIndex(Node\Expr\CallLike|Node\Attribute|Node\Expr\New_ $node): int
    {
        $args = $node instanceof Node\Expr\CallLike ? $node->getRawArgs() : $node->args;

        foreach ($args as $i => $arg) {
            if ($arg instanceof Node\Arg && null !== $arg->name) {
                return $i;
            }
        }

        return \PHP_INT_MAX;
    }

    private function getStringNamedArguments(Node\Expr\CallLike|Node\Attribute $node, ?string $argumentName = null, bool $isArgumentNamePattern = false): array
    {
        $args = $node instanceof Node\Expr\CallLike ? $node->getArgs() : $node->args;
        $argumentValues = [];

        foreach ($args as $arg) {
            if (!$isArgumentNamePattern && $arg->name?->toString() === $argumentName) {
                $argumentValues[] = $this->getStringValues($arg->value);
            } elseif ($isArgumentNamePattern && preg_match($argumentName, $arg->name?->toString() ?? '') > 0) {
                $argumentValues[] = $this->getStringValues($arg->value);
            }
        }

        return array_values(array_unique(array_filter(array_merge(...$argumentValues), static fn (string $value) => '' !== $value)));
    }

    /**
     * @return list<string> All the string values the node can resolve to
     */
    private function getStringValues(Node $node): array
    {
        if ($node instanceof Node\Scalar\String_) {
            return [$node->value];
        }

        if ($node instanceof Node\Expr\BinaryOp\Concat) {
            return $this->concatenate($this->getStringValues($node->left), $this->getStringValues($node->right));
        }

        if ($node instanceof Node\Scalar\InterpolatedString) {
            $values = [''];
            foreach ($node->parts as $part) {
                $values = $this->concatenate($values, $part instanceof Node\InterpolatedStringPart ? [$part->value] : $this->getStringValues($part));
            }

            return $values;
        }

        if ($node instanceof Node\Expr\Ternary) {
            // each branch is a message on its own, so keep the resolvable ones even when the other is dynamic
            return [
                ...$this->getStringValues($node->if ?? $node->cond),
                ...$this->getStringValues($node->else),
            ];
        }

        if ($node instanceof Node\Expr\BinaryOp\Coalesce) {
            return [
                ...$this->getStringValues($node->left),
                ...$this->getStringValues($node->right),
            ];
        }

        if ($node instanceof Node\Expr\Match_) {
            $values = [];
            foreach ($node->arms as $arm) {
                $values[] = $this->getStringValues($arm->body);
            }

            return array_merge(...$values);
        }

        if ($node instanceof Node\Expr\Assign) {
            return $this->getStringValues($node->expr);
        }

        if ($node instanceof Node\Expr\Variable || $node instanceof Node\Expr\CallLike) {
            // values are cached, as the same variables and methods can be reached many times while resolving a message
            if (null !== $values = $this->resolvedValues[$node] ?? null) {
                return $values;
            }

            // an empty list is cached first to stop methods calling themselves
            $this->resolvedValues[$node] = [];

            if ($node instanceof Node\Expr\Variable) {
                $expressions = $node->getAttribute(VariableResolver::ASSIGNED_VALUES, []);
            } else {
                $expressions = ($getReturnedValues = $node->getAttribute(CallResolver::RETURNED_VALUES)) ? $getReturnedValues() : [];
            }

            $values = [];
            foreach ($expressions as $expression) {
                $values[] = $this->getStringValues($expression);
            }

            return $this->resolvedValues[$node] = array_values(array_unique(array_merge(...$values)));
        }

        if ($node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch) {
            return ($getEnumValues = $node->getAttribute(CallResolver::ENUM_VALUES)) ? $getEnumValues() : [];
        }

        if ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            try {
                $reflection = new \ReflectionClass($node->class->toString());
                $constant = $reflection->getReflectionConstant($node->name->toString());
                if (false !== $constant && \is_string($constant->getValue())) {
                    return [$constant->getValue()];
                }
            } catch (\ReflectionException) {
            }
        }

        return [];
    }

    /**
     * @param list<string> $lefts
     * @param list<string> $rights
     *
     * @return list<string> All the combinations of the values, or none when there are too many
     */
    private function concatenate(array $lefts, array $rights): array
    {
        $values = [];
        foreach ($lefts as $left) {
            foreach ($rights as $right) {
                if (self::MAX_STRING_VALUES <= \count($values)) {
                    return [];
                }

                $values[] = $left.$right;
            }
        }

        return $values;
    }
}
