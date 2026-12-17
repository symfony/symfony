<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ExpressionLanguage\Node;

use Symfony\Component\ExpressionLanguage\Compiler;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
class ConditionalNode extends Node
{
    public function __construct(Node $expr1, Node $expr2, Node $expr3)
    {
        parent::__construct(
            ['expr1' => $expr1, 'expr2' => $expr2, 'expr3' => $expr3]
        );
    }

    public function compile(Compiler $compiler): void
    {
        if ($this->nodes['expr1'] === $this->nodes['expr2']) {
            $compiler
                ->raw('((')
                ->compile($this->nodes['expr1'])
                ->raw(') ?: (')
                ->compile($this->nodes['expr3'])
                ->raw('))')
            ;

            return;
        }

        $compiler
            ->raw('((')
            ->compile($this->nodes['expr1'])
            ->raw(') ? (')
            ->compile($this->nodes['expr2'])
            ->raw(') : (')
            ->compile($this->nodes['expr3'])
            ->raw('))')
        ;
    }

    public function evaluate(array $functions, array $values): mixed
    {
        if ($value = $this->nodes['expr1']->evaluate($functions, $values)) {
            return $this->nodes['expr1'] === $this->nodes['expr2'] ? $value : $this->nodes['expr2']->evaluate($functions, $values);
        }

        return $this->nodes['expr3']->evaluate($functions, $values);
    }

    public function toArray(): array
    {
        if ($this->nodes['expr1'] === $this->nodes['expr2']) {
            return ['(', $this->nodes['expr1'], ' ?: ', $this->nodes['expr3'], ')'];
        }

        return ['(', $this->nodes['expr1'], ' ? ', $this->nodes['expr2'], ' : ', $this->nodes['expr3'], ')'];
    }

    public function __toString()
    {
        if ($this->nodes['expr1'] !== $this->nodes['expr2']) {
            return parent::__toString();
        }

        // "a ?: b" uses the node of "a" twice, print it once
        $nodes = $this->nodes;
        unset($this->nodes['expr2']);

        try {
            return parent::__toString();
        } finally {
            $this->nodes = $nodes;
        }
    }
}
