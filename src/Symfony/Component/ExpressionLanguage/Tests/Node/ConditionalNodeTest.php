<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ExpressionLanguage\Tests\Node;

use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\ConditionalNode;
use Symfony\Component\ExpressionLanguage\Node\ConstantNode;

class ConditionalNodeTest extends AbstractNodeTestCase
{
    public static function getEvaluateData(): array
    {
        return [
            [1, new ConditionalNode(new ConstantNode(true), new ConstantNode(1), new ConstantNode(2))],
            [2, new ConditionalNode(new ConstantNode(false), new ConstantNode(1), new ConstantNode(2))],
            [3, new ConditionalNode($node = new ConstantNode(3), $node, new ConstantNode(2))],
            [2, new ConditionalNode($node = new ConstantNode(0), $node, new ConstantNode(2))],
            [2, new ConditionalNode($node = new ConstantNode('0'), $node, new ConstantNode(2))],
            [2, new ConditionalNode($node = new ConstantNode([]), $node, new ConstantNode(2))],
        ];
    }

    public static function getCompileData(): array
    {
        return [
            ['((true) ? (1) : (2))', new ConditionalNode(new ConstantNode(true), new ConstantNode(1), new ConstantNode(2))],
            ['((false) ? (1) : (2))', new ConditionalNode(new ConstantNode(false), new ConstantNode(1), new ConstantNode(2))],
            ['((3) ?: (2))', new ConditionalNode($node = new ConstantNode(3), $node, new ConstantNode(2))],
        ];
    }

    public static function getDumpData(): array
    {
        return [
            ['(true ? 1 : 2)', new ConditionalNode(new ConstantNode(true), new ConstantNode(1), new ConstantNode(2))],
            ['(false ? 1 : 2)', new ConditionalNode(new ConstantNode(false), new ConstantNode(1), new ConstantNode(2))],
            ['(3 ?: 2)', new ConditionalNode($node = new ConstantNode(3), $node, new ConstantNode(2))],
        ];
    }

    public function testToStringPrintsTheSharedNodeOfAShortTernaryOnce()
    {
        $node = new ConditionalNode($expr = new ConstantNode(3), $expr, new ConstantNode(2));

        $this->assertSame(<<<'EOF'
            ConditionalNode(
                ConstantNode(value: 3)
                ConstantNode(value: 2)
            )
            EOF, (string) $node);
        $this->assertSame($expr, $node->nodes['expr2']);
    }

    public function testToStringOfNestedShortTernaries()
    {
        $nodes = (new ExpressionLanguage())->parse(str_repeat('(', 20).'a'.str_repeat(' ?: b)', 20), ['a', 'b'])->getNodes();

        $this->assertSame(60, substr_count((string) $nodes, "\n"));
    }
}
