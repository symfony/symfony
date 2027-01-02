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
use PhpParser\NodeVisitorAbstract;

/**
 * Replaces "self", "static" and "parent" with the class they refer to when a constant is read from them.
 *
 * Names must have been resolved by the NameResolver beforehand.
 *
 * @internal
 */
final class RelativeClassNameResolver extends NodeVisitorAbstract
{
    /**
     * @var list<Node\Stmt\ClassLike>
     */
    private array $classes;

    public function beforeTraverse(array $nodes): ?array
    {
        $this->classes = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = $node;
        } elseif ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name && $node->class->isSpecialClassName() && $class = end($this->classes)) {
            if ('parent' === $node->class->toLowerString()) {
                $name = $class instanceof Node\Stmt\Class_ ? $class->extends : null;
            } else {
                $name = $class->namespacedName;
            }

            if (null !== $name) {
                $node->class = new Node\Name\FullyQualified($name, $node->class->getAttributes());
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
        }

        return null;
    }
}
