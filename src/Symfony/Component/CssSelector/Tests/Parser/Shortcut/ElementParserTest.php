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
use Symfony\Component\CssSelector\Parser\Shortcut\ElementParser;

/**
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 */
class ElementParserTest extends TestCase
{
    #[DataProvider('getParseTestData')]
    public function testParse($source, $representation, int $specificity)
    {
        $parser = new ElementParser();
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
            ['*', 'Element[*]', 0],
            ['testel', 'Element[testel]', 1],
            ['testns|*', 'Element[testns|*]', 0],
            ['testns|testel', 'Element[testns|testel]', 1],
        ];
    }
}
