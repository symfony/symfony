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
 *
 * @implements \IteratorAggregate<Node, Node>
 */
class ArrayNode extends Node implements \IteratorAggregate, \Countable
{
    protected int $index;

    public function __construct()
    {
        $this->index = -1;
    }

    public function addElement(Node $value, ?Node $key = null): void
    {
        $key ??= new ConstantNode(++$this->index);

        array_push($this->nodes, $key, $value);
    }

    /**
     * Compiles the node to PHP.
     */
    public function compile(Compiler $compiler): void
    {
        $compiler->raw('[');
        $this->compileArguments($compiler);
        $compiler->raw(']');
    }

    public function evaluate(array $functions, array $values): array
    {
        $result = [];
        foreach ($this as $key => $value) {
            $result[$key->evaluate($functions, $values)] = $value->evaluate($functions, $values);
        }

        return $result;
    }

    public function toArray(): array
    {
        $isList = $this->isList();
        $array = [];
        foreach ($this as $key => $value) {
            $array[] = ', ';
            if (!$isList) {
                // Non-literal hash keys must be enclosed in parentheses.
                if (!$key instanceof ConstantNode || !(\is_string($key->attributes['value']) || ((\is_int($key->attributes['value']) || \is_float($key->attributes['value'])) && $key->attributes['value'] >= 0))) {
                    $array[] = '(';
                    $array[] = $key;
                    $array[] = ')';
                } else {
                    $array[] = $key;
                }
                $array[] = ': ';
            }
            $array[] = $value;
        }
        $array[0] = $isList ? '[' : '{';
        $array[] = $isList ? ']' : '}';

        return $array;
    }

    public function getIterator(): \Generator
    {
        foreach (array_chunk($this->nodes, 2) as $pair) {
            yield $pair[0] => $pair[1];
        }
    }

    public function count(): int
    {
        return intdiv(\count($this->nodes), 2);
    }

    /**
     * Checks whether this ArrayNode represents a list.
     *
     * Will check whether the keys are `ConstantNode`s representing numbers from `0` to `count($array) - 1`
     */
    public function isList(): bool
    {
        $key = 0;
        for ($i = 0; $i < \count($this->nodes); $i += 2) {
            if (!$this->nodes[$i] instanceof ConstantNode || $key++ !== $this->nodes[$i]->attributes['value']) {
                return false;
            }
        }

        return true;
    }

    protected function getKeyValuePairs(): array
    {
        $pairs = [];
        foreach (array_chunk($this->nodes, 2) as $pair) {
            $pairs[] = ['key' => $pair[0], 'value' => $pair[1]];
        }

        return $pairs;
    }

    protected function compileArguments(Compiler $compiler, bool $withKeys = true): void
    {
        $first = true;
        foreach ($this as $key => $value) {
            if (!$first) {
                $compiler->raw(', ');
            }
            $first = false;

            if ($withKeys) {
                $compiler
                    ->compile($key)
                    ->raw(' => ')
                ;
            }

            $compiler->compile($value);
        }
    }
}
