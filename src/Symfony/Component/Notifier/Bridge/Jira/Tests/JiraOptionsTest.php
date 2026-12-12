<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Bridge\Jira\JiraOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class JiraOptionsTest extends TestCase
{
    #[DataProvider('provideOptions')]
    public function testToArray(array $expectedOptions)
    {
        $options = new JiraOptions()
            ->assignee($expectedOptions['fields']['assignee'])
            ->attachment($expectedOptions['fields']['attachment'])
            ->description($expectedOptions['fields']['description'])
            ->dueDate($expectedOptions['fields']['duedate'])
            ->issueRestriction($expectedOptions['fields']['issuerestriction'])
            ->issueType($expectedOptions['fields']['issuetype'])
            ->labels($expectedOptions['fields']['labels'])
            ->parent($expectedOptions['fields']['parent'])
            ->priority($expectedOptions['fields']['priority'])
            ->project($expectedOptions['fields']['project'])
            ->reporter($expectedOptions['fields']['reporter'])
            ->summary($expectedOptions['fields']['summary'])
            ->customField('customfield_10000', $expectedOptions['fields']['customfield_10000'])
            ->properties($expectedOptions['properties'])
            ->transition($expectedOptions['transition'])
            ->update($expectedOptions['update'])
            ->updateHistory(true);

        $this->assertSame($expectedOptions['fields']['project']['id'], $options->getRecipientId());
        $this->assertTrue($options->getUpdateHistory());
        $this->assertSame($expectedOptions, $options->toArray());
    }

    public static function provideOptions(): iterable
    {
        yield [[
            'fields' => [
                'assignee' => [
                    'accountId' => 'A',
                ],
                'attachment' => [new File(__DIR__.'/attachment.txt')],
                'description' => [
                    'version' => 1,
                    'type' => 'doc',
                    'content' => [
                        [
                            'type' => 'paragraph',
                            'content' => [
                                [
                                    'type' => 'text',
                                    'text' => 'B',
                                ],
                            ],
                        ],
                    ],
                ],
                'duedate' => '2026-12-25',
                'issuerestriction' => [
                    'projectrole' => [
                        [
                            'restrictionValue' => 'C',
                        ],
                    ],
                ],
                'issuetype' => [
                    'id' => 'D',
                    'name' => 'E',
                ],
                'labels' => ['F'],
                'parent' => [
                    'id' => 'G',
                    'key' => 'H',
                ],
                'priority' => [
                    'id' => 'I',
                    'name' => 'J',
                ],
                'project' => [
                    'id' => 'K',
                    'key' => 'L',
                ],
                'reporter' => [
                    'accountId' => 'M',
                ],
                'summary' => 'N',
                'customfield_10000' => '2026-12-24',
            ],
            'properties' => [
                [
                    'key' => 'O',
                    'value' => 'P',
                ],
            ],
            'transition' => [
                'id' => 1,
            ],
            'update' => [
                'issuelinks' => [
                    [
                        'add' => [
                            'type' => [
                                'name' => 'Relates',
                            ],
                            'inwardIssue' => [
                                'id' => 'Q',
                            ],
                        ],
                    ],
                ],
            ],
        ]];
    }

    public function testToArrayWithoutOptions()
    {
        $options = new JiraOptions();

        $this->assertNull($options->getRecipientId());
        $this->assertNull($options->getUpdateHistory());
        $this->assertEmpty($options->toArray());
    }

    public function testProjectKeyAsRecipientId()
    {
        $options = new JiraOptions()->project(['key' => 'L']);

        $this->assertSame('L', $options->getRecipientId());
    }
}
