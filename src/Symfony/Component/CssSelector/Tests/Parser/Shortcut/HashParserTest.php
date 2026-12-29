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
use Symfony\Component\CssSelector\Parser\Shortcut\HashParser;

/**
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 */
class HashParserTest extends TestCase
{
    #[DataProvider('getParseTestData')]
    public function testParse($source, $representation, int $specificity)
    {
        $parser = new HashParser();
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
            ['#testid', 'Hash[Element[*]#testid]', 100],
            ['*#testid', 'Hash[Element[*]#testid]', 100],
            ['testel#testid', 'Hash[Element[testel]#testid]', 101],
            ['testns|#testid', 'Hash[Element[testns|*]#testid]', 100],
            ['testns|*#testid', 'Hash[Element[testns|*]#testid]', 100],
            ['testns|testel#testid', 'Hash[Element[testns|testel]#testid]', 101],
        ];
    }
}
