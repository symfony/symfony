<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GithubDiscussions\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\GithubDiscussions\GithubDiscussionsOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubDiscussionsOptionsTest extends TestCase
{
    public function testToArrayWithAllOptions()
    {
        $options = (new GithubDiscussionsOptions())
            ->setRepositoryId('MDEwOlJlcG9zaXRvcnk0NTgwNTg=')
            ->setCategoryId('DIC_kwDOAAb9Ss4B-jSg')
            ->setTitle('Foo')
            ->setBody('Bar')
            ->setClientMutationId('Baz');

        $expectedOptions = [
            'repositoryId' => 'MDEwOlJlcG9zaXRvcnk0NTgwNTg=',
            'categoryId' => 'DIC_kwDOAAb9Ss4B-jSg',
            'title' => 'Foo',
            'body' => 'Bar',
            'clientMutationId' => 'Baz',
        ];

        $this->assertSame('MDEwOlJlcG9zaXRvcnk0NTgwNTg=', $options->getRecipientId());
        $this->assertSame($expectedOptions, $options->toArray());
    }

    public function testToArrayWithoutOptions()
    {
        $options = new GithubDiscussionsOptions();

        $this->assertContainsOnlyNull($options->toArray());
    }
}
