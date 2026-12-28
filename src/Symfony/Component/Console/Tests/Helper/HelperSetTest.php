<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Helper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\HelperInterface;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;

class HelperSetTest extends TestCase
{
    public function testConstructorUsesOnlyStringKeysAsAliases()
    {
        $formatter = new FormatterHelper();
        $question = new QuestionHelper();
        $helpers = new HelperSet([$formatter, 'ask' => $question]);

        $this->assertFalse($helpers->has('0'));
        $this->assertSame($formatter, $helpers->get('formatter'));
        $this->assertSame($question, $helpers->get('question'));
        $this->assertSame($question, $helpers->get('ask'));
    }

    public function testSetRegistersTheHelperByNameAndAlias()
    {
        $helpers = new HelperSet();
        $helper = $this->createMock(HelperInterface::class);
        $helper->method('getName')->willReturn('question');
        $helper->expects($this->once())->method('setHelperSet')->with($this->identicalTo($helpers));

        $helpers->set($helper, 'ask');

        $this->assertTrue($helpers->has('question'));
        $this->assertTrue($helpers->has('ask'));
        $this->assertSame($helper, $helpers->get('ask'));
    }

    public function testSetReplacesTheHelperWithTheSameName()
    {
        $helpers = new HelperSet([new FormatterHelper()]);
        $replacement = new FormatterHelper();

        $helpers->set($replacement);

        $this->assertSame($replacement, $helpers->get('formatter'));
        $this->assertSame($helpers, $replacement->getHelperSet());
    }

    public function testGetThrowsForUnknownHelper()
    {
        $helpers = new HelperSet();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The helper "foo" is not defined.');

        $helpers->get('foo');
    }

    public function testIterationPreservesHelperNamesAndAliases()
    {
        $helpers = new HelperSet();
        $formatter = new FormatterHelper();
        $question = new QuestionHelper();

        $helpers->set($formatter, 'format');
        $helpers->set($question, 'ask');

        $this->assertSame([
            'formatter' => $formatter,
            'format' => $formatter,
            'question' => $question,
            'ask' => $question,
        ], iterator_to_array($helpers));
    }
}
