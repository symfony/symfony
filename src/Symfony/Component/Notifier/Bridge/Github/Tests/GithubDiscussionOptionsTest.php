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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Github\GithubDiscussionOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubDiscussionOptionsTest extends TestCase
{
    public function testToArrayWithAllOptions()
    {
        $options = new GithubDiscussionOptions()
            ->repositoryId('MDEwOlJlcG9zaXRvcnk0NTgwNTg=')
            ->categoryId('DIC_kwDOAAb9Ss4B-jSg')
            ->title('Foo')
            ->body('Bar')
            ->clientMutationId('Baz');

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

    public function testToArrayWithEmptyStrings()
    {
        $options = new GithubDiscussionOptions()
            ->repositoryId('')
            ->categoryId('')
            ->title('')
            ->body('')
            ->clientMutationId('');

        $this->assertSame([], $options->toArray());
    }

    public function testToArrayWithoutOptions()
    {
        $options = new GithubDiscussionOptions();

        $this->assertSame([], $options->toArray());
    }
}
