<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder\Tests\Iterator;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Iterator\FilenameFilterIterator;

class FilenameFilterIteratorTest extends IteratorTestCase
{
    #[DataProvider('getAcceptData')]
    public function testAccept($matchPatterns, $noMatchPatterns, $expected)
    {
        $inner = new InnerNameIterator(['test.php', 'test.py', 'foo.php']);

        $iterator = new FilenameFilterIterator($inner, $matchPatterns, $noMatchPatterns);

        $this->assertIterator($expected, $iterator);
    }

    public static function getAcceptData()
    {
        return [
            [['test.*'], [], ['test.php', 'test.py']],
            [['test.*', '*.php'], [], ['test.php', 'test.py', 'foo.php']],
            [['*.php'], ['/^test/'], ['foo.php']],
            [['/^test/'], ['*.php'], ['test.py']],
            [[], ['*.py', '/^foo/'], ['test.php']],
            [[], ['test.*'], ['foo.php']],
            [['*.php'], ['test.*'], ['foo.php']],
            [['*.php', '*.py'], ['foo.*'], ['test.php', 'test.py']],
            [['/\.php$/'], [], ['test.php', 'foo.php']],
            [[], ['/\.php$/'], ['test.py']],
            [['{*.php,*.py}'], [], ['test.php', 'test.py', 'foo.php']],
            [['/\.php$/S'], [], ['test.php', 'foo.php']],
            [['/\.php$/X'], [], ['test.php', 'foo.php']],
            [['/(?<name>test)|(?<name>foo)/J'], [], ['test.php', 'test.py', 'foo.php']],
            [[], ['/\.php$/J'], ['test.py']],
            ...(false !== @preg_match('//r', '') ? [
                [['/\.php$/r'], [], ['test.php', 'foo.php']],
                [[], ['/\.php$/r'], ['test.py']],
            ] : []),
        ];
    }
}
