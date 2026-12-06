<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Github\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Github\GithubIssueOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubIssueOptionsTest extends TestCase
{
    public function testToArrayWithAllOptions()
    {
        $options = new GithubIssueOptions()
            ->setRepository('foo/bar')
            ->setTitle('Foo')
            ->setBody('Bar')
            ->setStatus('A')
            ->setMilestone('B')
            ->setLabels(['C'])
            ->setAssignees(['D'])
            ->setIssueFieldValues([['field_id' => 1, 'value' => 'E']])
            ->setType('F')
            ->setParentIssueId(2);

        $expectedOptions = [
            'title' => 'Foo',
            'body' => 'Bar',
            'status' => 'A',
            'milestone' => 'B',
            'labels' => ['C'],
            'assignees' => ['D'],
            'issue_field_values' => [['field_id' => 1, 'value' => 'E']],
            'type' => 'F',
            'parent_issue_id' => 2,
        ];

        $this->assertSame('foo/bar', $options->getRecipientId());
        $this->assertSame($expectedOptions, $options->toArray());
    }

    public function testToArrayWithoutOptions()
    {
        $options = new GithubIssueOptions();

        $this->assertEmpty($options->toArray());
    }

    #[TestWith(['Foo', 'Bar'])]
    #[TestWith([0, 2])]
    public function testUnionTypeOptions(string|int $title, string|int $milestone)
    {
        $options = new GithubIssueOptions()
            ->setTitle($title)
            ->setMilestone($milestone);

        $expectedOptions = [
            'title' => (string) $title,
            'milestone' => $milestone,
        ];

        $this->assertSame($expectedOptions, $options->toArray());
    }

    #[TestWith([['Foo'], ['Bar'], [['field_id' => 1, 'value' => 'Baz']]])]
    #[TestWith([[], [], [['field_id' => 1, 'value' => 2]]])]
    #[TestWith([[], [], [['field_id' => 1, 'value' => []]]])]
    public function testToArrayWithArrayOptions(array $labels, array $assignees, array $issueFieldValues)
    {
        $options = new GithubIssueOptions()
            ->setLabels($labels)
            ->setAssignees($assignees)
            ->setIssueFieldValues($issueFieldValues);

        $expectedOptions = [
            'labels' => $labels,
            'assignees' => $assignees,
            'issue_field_values' => $issueFieldValues,
        ];

        $this->assertSame($expectedOptions, $options->toArray());
    }
}
