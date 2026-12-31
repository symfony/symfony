<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Tests\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Arc;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Dumper\DumperInterface;
use Symfony\Component\Workflow\Dumper\GraphvizDumper;
use Symfony\Component\Workflow\Dumper\MermaidDumper;
use Symfony\Component\Workflow\Dumper\PlantUmlDumper;
use Symfony\Component\Workflow\Dumper\StateMachineGraphvizDumper;
use Symfony\Component\Workflow\Transition;

class ConditionalTargetTest extends TestCase
{
    #[DataProvider('provideDumpers')]
    public function testConditionIsShownOnlyOnTheMatchingEdge(DumperInterface $dumper, string $expected)
    {
        $transition = new Transition('submit', 'draft', [new Arc('approved', 1, 'subject.amount < 1000'), 'review']);
        $dump = $dumper->dump(new Definition([], [$transition]));

        $this->assertStringContainsString($expected, $dump);
        $this->assertSame(1, substr_count($dump, 'subject.amount'));
    }

    public static function provideDumpers(): iterable
    {
        yield 'Graphviz' => [new GraphvizDumper(), '-> place_'.sha1('approved').' [style="solid",label="[subject.amount < 1000]"]'];
        yield 'Graphviz state machine' => [new StateMachineGraphvizDumper(), '-> place_'.sha1('approved').' [label="submit [subject.amount < 1000]"'];
        yield 'Mermaid' => [new MermaidDumper(MermaidDumper::TRANSITION_TYPE_WORKFLOW), 'transition0-->|"[subject.amount < 1000]"|place1'];
        yield 'Mermaid state machine' => [new MermaidDumper(MermaidDumper::TRANSITION_TYPE_STATEMACHINE), 'place0-->|"submit [subject.amount < 1000]"|place1'];
        yield 'PlantUML' => [new PlantUmlDumper(PlantUmlDumper::WORKFLOW_TRANSITION), '"submit" --> "approved": "[subject.amount < 1000]"'];
        yield 'PlantUML state machine' => [new PlantUmlDumper(PlantUmlDumper::STATEMACHINE_TRANSITION), '"draft" --> "approved": "submit [subject.amount < 1000]"'];
    }

    public function testWeightedConditionWithQuotes()
    {
        $transition = new Transition('submit', [new Arc('draft', 3)], [new Arc('approved', 2, 'subject.status == "ready"')]);
        $definition = new Definition([], [$transition]);

        $this->assertStringContainsString('label="2 [subject.status == \"ready\"]"', (new GraphvizDumper())->dump($definition));
        $this->assertStringContainsString('2 [subject.status == #quot;ready#quot;]', (new MermaidDumper(MermaidDumper::TRANSITION_TYPE_WORKFLOW))->dump($definition));
        $dump = (new PlantUmlDumper(PlantUmlDumper::WORKFLOW_TRANSITION))->dump($definition);
        $this->assertStringContainsString('"draft" --> "submit": 3', $dump);
        $this->assertStringContainsString('"submit" --> "approved": "[subject.status == <U+0022>ready<U+0022>]" (2)', $dump);
    }
}
