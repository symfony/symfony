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
use PhpParser\NodeVisitor;

/**
 * @author Mathieu Santostefano <msantostefano@protonmail.com>
 *
 * Code mostly comes from https://github.com/php-translation/extractor/blob/master/src/Visitor/Php/Symfony/Constraint.php
 */
final class ConstraintVisitor extends AbstractVisitor implements NodeVisitor
{
    private const TRANSLATION_DOMAIN = 'translationDomain';

    public function __construct(
        private readonly array $constraintClassNames = [],
    ) {
    }

    public function beforeTraverse(array $nodes): ?Node
    {
        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if (!$node instanceof Node\Expr\MethodCall || !\in_array($method = $this->getMethodName($node), ['setTranslationDomain', 'disableTranslation'], true)) {
            return null;
        }

        $call = $node->var;
        while ($call instanceof Node\Expr\MethodCall && 'buildViolation' !== $this->getMethodName($call)) {
            $call = $call->var;
        }

        // the last call of the chain wins, and it is entered first
        if ($call instanceof Node\Expr\MethodCall && !$call->hasAttribute(self::TRANSLATION_DOMAIN)) {
            $domain = 'disableTranslation' === $method ? false : $this->getStringArguments($node, $this->hasNodeNamedArguments($node) ? 'translationDomain' : 0)[0] ?? 'validators';
            $call->setAttribute(self::TRANSLATION_DOMAIN, $domain);
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\Class_) {
            $this->extractDefaultMessages($node);

            return null;
        }

        if ($node instanceof Node\Expr\MethodCall) {
            if (\in_array($this->getMethodName($node), ['buildViolation', 'addViolation'], true) && false !== $domain = $node->getAttribute(self::TRANSLATION_DOMAIN, 'validators')) {
                foreach ($this->getStringArguments($node, 0 < $this->nodeFirstNamedArgumentIndex($node) ? 0 : 'message') as $message) {
                    $this->addMessageToCatalogue($message, $domain, $node->getStartLine());
                }
            }

            return null;
        }

        if (!$node instanceof Node\Expr\New_ && !$node instanceof Node\Attribute) {
            return null;
        }

        $className = $node instanceof Node\Attribute ? $node->name : $node->class;
        if (!$className instanceof Node\Name) {
            return null;
        }

        // some constraints, like "Positive", have no validator of the same name
        if (!str_starts_with($className->toString(), 'Symfony\\Component\\Validator\\Constraints\\') && !array_intersect($className->getParts(), $this->constraintClassNames)) {
            return null;
        }

        $arg = $node->args[0] ?? null;
        if (!$arg instanceof Node\Arg) {
            return null;
        }

        if ($this->hasNodeNamedArguments($node)) {
            $messages = $this->getStringArguments($node, '/message/i', true);
        } else {
            if (!$arg->value instanceof Node\Expr\Array_) {
                // There is no way to guess which argument is a message to be translated.
                return null;
            }

            $messages = [];
            $options = $arg->value;

            foreach ($options->items as $item) {
                if (!$item->key instanceof Node\Scalar\String_) {
                    continue;
                }

                if (false === stripos($item->key->value ?? '', 'message')) {
                    continue;
                }

                if (!$item->value instanceof Node\Scalar\String_) {
                    continue;
                }

                $messages[] = $item->value->value;
            }
        }

        foreach ($messages as $message) {
            $this->addMessageToCatalogue($message, 'validators', $node->getStartLine());
        }

        return null;
    }

    public function afterTraverse(array $nodes): ?Node
    {
        return null;
    }

    private function getMethodName(Node\Expr\MethodCall $node): ?string
    {
        return $node->name instanceof Node\Identifier ? $node->name->name : null;
    }

    /**
     * Extracts the messages that a constraint uses when it is declared without its own ones.
     */
    private function extractDefaultMessages(Node\Stmt\Class_ $class): void
    {
        $parent = $class->extends?->toString() ?? '';

        if ('Symfony\\Component\\Validator\\Constraint' !== $parent && !str_starts_with($parent, 'Symfony\\Component\\Validator\\Constraints\\')) {
            return;
        }

        $defaults = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $defaults[] = [$item->name->name, $item->default];
            }
        }
        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->var instanceof Node\Expr\Variable) {
                $defaults[] = [$param->var->name, $param->default];
            }
        }

        foreach ($defaults as [$name, $default]) {
            if ($default instanceof Node\Scalar\String_ && false !== stripos($name, 'message')) {
                $this->addMessageToCatalogue($default->value, 'validators', $default->getStartLine());
            }
        }
    }
}
