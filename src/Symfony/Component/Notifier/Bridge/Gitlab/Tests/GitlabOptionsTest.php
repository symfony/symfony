<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gitlab\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Gitlab\GitlabOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class GitlabOptionsTest extends TestCase
{
    public function testToArrayWithAllOptions()
    {
        $options = new GitlabOptions()
            ->setProjectId('0')
            ->setTitle('A')
            ->setAssigneeId(1)
            ->setAssigneeIds(['C', 'D'])
            ->setConfidential(true)
            ->setCreatedAt('2026-12-24T00:00:00Z')
            ->setDescription('E')
            ->setDiscussionToResolve('F')
            ->setDueDate('2026-12-25')
            ->setEpicId(2)
            ->setIid(3)
            ->setIssueType('G')
            ->setLabels('H,I')
            ->setMergeRequestToResolveDiscussionsOf(4)
            ->setMilestoneId(5)
            ->setMilestone('J')
            ->setSeverity('K')
            ->setStartDate('2026-12-25')
            ->setWeight(6);

        $expectedOptions = [
            'id' => '0',
            'title' => 'A',
            'assignee_id' => 1,
            'assignee_ids' => ['C', 'D'],
            'confidential' => true,
            'created_at' => '2026-12-24T00:00:00Z',
            'description' => 'E',
            'discussion_to_resolve' => 'F',
            'due_date' => '2026-12-25',
            'epic_id' => 2,
            'iid' => 3,
            'issue_type' => 'G',
            'labels' => 'H,I',
            'merge_request_to_resolve_discussions_of' => 4,
            'milestone_id' => 5,
            'milestone' => 'J',
            'severity' => 'K',
            'start_date' => '2026-12-25',
            'weight' => 6,
        ];

        $this->assertSame('0', $options->getRecipientId());
        $this->assertSame($expectedOptions, $options->toArray());
    }

    public function testToArrayWithoutOptions()
    {
        $options = new GitlabOptions();

        $this->assertEmpty($options->toArray());
    }

    #[TestWith([0, 1])]
    #[TestWith([['0'], '1'])]
    public function testUnionTypeOptions(int|array $assigneeIds, int|string $iid)
    {
        $options = new GitlabOptions()
            ->setAssigneeIds($assigneeIds)
            ->setIid($iid);

        $expectedOptions = [
            'assignee_ids' => $assigneeIds,
            'iid' => $iid,
        ];

        $this->assertSame($expectedOptions, $options->toArray());
    }
}
