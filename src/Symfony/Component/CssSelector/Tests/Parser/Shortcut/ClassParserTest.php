<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests\Parser\Shortcut;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\Node\SelectorNode;
use Symfony\Component\CssSelector\Parser\Shortcut\ClassParser;

/**
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 */
class ClassParserTest extends TestCase
{
    #[DataProvider('getParseTestData')]
    public function testParse($source, $representation, int $specificity)
    {
        $parser = new ClassParser();
        $selectors = $parser->parse($source);
        $this->assertCount(1, $selectors);

        /** @var SelectorNode $selector */
        $selector = $selectors[0];
        $this->assertEquals($representation, (string) $selector->getTree());
        $this->assertSame($specificity, $selector->getSpecificity()->getValue());
    }

    public static function getParseTestData()
    {
        return [
            ['.testclass', 'Class[Element[*].testclass]', 10],
            ['*.testclass', 'Class[Element[*].testclass]', 10],
            ['testel.testclass', 'Class[Element[testel].testclass]', 11],
            ['testns|.testclass', 'Class[Element[testns|*].testclass]', 10],
            ['testns|*.testclass', 'Class[Element[testns|*].testclass]', 10],
            ['testns|testel.testclass', 'Class[Element[testns|testel].testclass]', 11],
        ];
    }
}
