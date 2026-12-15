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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\OutputWrapper;

class OutputWrapperTest extends TestCase
{
    #[DataProvider('textProvider')]
    public function testBasicWrap(string $text, int $width, bool $allowCutUrls, string $expected)
    {
        $wrapper = new OutputWrapper($allowCutUrls);
        $result = $wrapper->wrap($text, $width);
        $this->assertEquals($expected, $result);
    }

    public function testWrapWithCustomBreak()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame('November', $wrapper->wrap('November', 80, '<br>'));
        $this->assertSame('one<br>November', $wrapper->wrap('one November', 8, '<br>'));
        $this->assertSame('one <br>', $wrapper->wrap('one <br>', 80, '<br>'));
        $this->assertSame('one$1two', $wrapper->wrap('one two', 3, '$1'));
    }

    public function testWrapTreatsCrlfAsALineBreak()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("one\r\ntwo", $wrapper->wrap("one\r\ntwo", 80, "\r\n"));
        $this->assertSame('one<br><br>two', $wrapper->wrap("one \r\n\r\ntwo", 80, '<br>'));
        $this->assertSame('<info>one</info><br>https://example.com/<br>two', $wrapper->wrap("<info>one</info>\r\nhttps://example.com/\r\ntwo", 80, '<br>'));
        $this->assertSame("one\ntwo", $wrapper->wrap("one\r\ntwo\r\n", 80));
        $this->assertSame("one\rtwo", $wrapper->wrap("one\rtwo", 80, '<br>'));
        $this->assertSame("one\rtwo e\u{301}", $wrapper->wrap("one\rtwo e\u{301}", 80, '<br>'));
    }

    public function testWrapReplacesMalformedUtf8()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("Lorem\n\u{FFFD}\nipsum", $wrapper->wrap("Lorem \xB3 ipsum", 5));
        $this->assertSame("Lorem\n\u{FFFD}", $wrapper->wrap("Lorem \xF0\x9F", 5));
        $this->assertSame("<info>Lorem\n\u{FFFD}</info>\nhttps://example.com/\nipsum ", $wrapper->wrap("<info>Lorem \xB3</info> https://example.com/\nipsum \n", 5));
    }

    public function testWrapBreaksMalformedUtf8LikeValidText()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame($wrapper->wrap('Lorem X ipsum', 5), str_replace("\u{FFFD}", 'X', $wrapper->wrap("Lorem \xB3 ipsum", 5)));
    }

    public function testWrapCountsWideCharactersAsTwoColumns()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("日本語\nテキス\nト", $wrapper->wrap('日本語テキスト', 6));
        $this->assertSame("日本\n語テ\nキス\nト", $wrapper->wrap('日本語テキスト', 5));
        $this->assertSame("日\n本", $wrapper->wrap('日本', 1));
        $this->assertSame("abc\n日本語\ndef", $wrapper->wrap('abc 日本語 def', 6));
        $this->assertSame("a日本\nb", $wrapper->wrap('a日本b', 5));
        $this->assertSame("<info>日本\n語</info>", $wrapper->wrap('<info>日本語</info>', 5));
        $this->assertSame("日本\nhttps://日本語.example.com/", $wrapper->wrap('日本 https://日本語.example.com/', 5));
    }

    public function testWrapKeepsGraphemeClustersTogether()
    {
        $wrapper = new OutputWrapper();
        // older versions of symfony/string measure an emoji sequence as the sum of its parts
        $emojiWidth = Helper::width('👍🏽');

        $this->assertSame('a👍🏽x', $wrapper->wrap('a👍🏽x', $emojiWidth + 2));
        $this->assertSame("a👍🏽\nx", $wrapper->wrap('a👍🏽x', $emojiWidth + 1));
        $this->assertSame("a\n👩‍💻\nb", $wrapper->wrap('a👩‍💻b', 2));
        $this->assertSame("👩‍💻\nx", $wrapper->wrap('👩‍💻x', 1));
        // PCRE2 before 10.44 joins an emoji to the emoji sequence before it, making a grapheme wider than the line
        $this->assertStringNotContainsString("\u{200D}\n", $wrapper->wrap('👩‍💻❤️‍🔥', 2));
        $this->assertSame("e\u{301}e\u{301}\nx", $wrapper->wrap("e\u{301}e\u{301}x", 2));
        $this->assertSame("<info>🇵🇱\nx</info>", $wrapper->wrap('<info>🇵🇱x</info>', 2));
        $this->assertSame("বাংলা\nবাংলা", $wrapper->wrap('বাংলা বাংলা', 10));
        $this->assertSame("\u{1100}\u{1100}\u{1161}\nx", $wrapper->wrap("\u{1100}\u{1100}\u{1161}x", 4));
    }

    public function testWrapKeepsNoncharactersOfTheText()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("aaaa\n\u{FDD0}bbb\nb", $wrapper->wrap("aaaa\u{FDD0}bbbb", 4));
        $this->assertSame("\u{FDD0}日本", $wrapper->wrap("\u{FDD0}日本", 5));
    }

    public function testWrapKeepsEscapedTagDelimitersWithTheirBackslash()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("aaaa\\<\nb", $wrapper->wrap('aaaa\<b', 5));
        $this->assertSame("aaaa\\>\nb", $wrapper->wrap('aaaa\>b', 5));
        $this->assertSame('aaa\<b', $wrapper->wrap('aaa\<b', 5));
        $this->assertSame("aaaa\\<\n/b\\>c", $wrapper->wrap('aaaa\</b\>c', 5));
    }

    public function testWrapCountsEscapedTagsAsText()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("Expected\narray\\<int>\nhere", $wrapper->wrap('Expected array\<int> here', 12));
        $this->assertSame("Unexpected\n\\</foo\\> tag", $wrapper->wrap('Unexpected \</foo\> tag', 12));
        $this->assertSame("aaaa\n\\<b><info>c</info> d", $wrapper->wrap('aaaa \<b><info>c</info> d', 8));

        $text = OutputFormatter::escape(str_repeat('array<int> ', 10000));
        $this->assertSame($text, str_replace("\n", ' ', $wrapper->wrap($text, 120)));

        $text = '<info>foo</info> <a'.str_repeat(' \<b\>', 10000);
        $this->assertSame($text, str_replace("\n", ' ', $wrapper->wrap($text, 120)));
    }

    public function testWrapCountsEscapedTagDelimitersAsOneColumn()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("Expected array\\<int\\>\nhere", $wrapper->wrap('Expected array\<int\> here', 19));
        $this->assertSame("\\<b\\>\\<b\\>\n\\<b\\>", $wrapper->wrap('\<b\>\<b\>\<b\>', 6));
        $this->assertSame("a\\\\<b\nc", $wrapper->wrap('a\\\<b c', 4));
        $this->assertSame("<info>a\\<b</info>\nc", $wrapper->wrap('<info>a\<b</info> c', 3));
        $this->assertSame("日本\\<\nb", $wrapper->wrap('日本\<b', 5));
        $this->assertSame("\u{FFFD}\\<\nb", $wrapper->wrap("\xB3\\<b", 2));
        $this->assertSame('Expected array\<int\> here', $wrapper->wrap('Expected array\<int\> here', 5000));
    }

    public function testWrapDoesNotCountTagsInTheWidth()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame('aaaa <info>bbbb</info> cccc', $wrapper->wrap('aaaa <info>bbbb</info> cccc', 14));
        $this->assertSame("aaaa <info>bbbb</info>\ncccc", $wrapper->wrap('aaaa <info>bbbb</info> cccc', 9));
        $this->assertSame("<href=https://symfony.com>aaaa</>\nbbbb", $wrapper->wrap('<href=https://symfony.com>aaaa</> bbbb', 4));
        $this->assertSame("aaaa\n</>\n<info>", $wrapper->wrap("aaaa\n</>\n<info>", 4));
        $this->assertSame("<info>\\<\nb\n>\nc", $wrapper->wrap('<info>\<b>c', 1));
        $this->assertSame("<href=https://example.com>abcdefghij\nklmnopqrst\nuvwxyz</> end", $wrapper->wrap('<href=https://example.com>abcdefghijklmnopqrstuvwxyz</> end', 10));
    }

    public function testWrapCountsUrlsWithTheirWidthWithoutCuttingThem()
    {
        $wrapper = new OutputWrapper();

        $this->assertSame("aaaa\nhttp://a.b", $wrapper->wrap('aaaa http://a.b', 12));
        $this->assertSame("See\nhttps://symfony.com/doc/current/console.html\nfor more", $wrapper->wrap('See https://symfony.com/doc/current/console.html for more', 10));
        $this->assertSame("See\n<href=https://symfony.com>https://symfony.com/doc</>\nfor more", $wrapper->wrap('See <href=https://symfony.com>https://symfony.com/doc</> for more', 10));
        $this->assertSame("See\n(https://symfony.com/doc/current/console.html)\nfor more", $wrapper->wrap('See (https://symfony.com/doc/current/console.html) for more', 10));
        $this->assertSame("aaaaaaaaaa\naaahttps://symfony.com/doc", $wrapper->wrap('aaaaaaaaaaaaahttps://symfony.com/doc', 10));
        $this->assertSame('<info>aaa</info>https://symfony.com/doc', $wrapper->wrap('<info>aaa</info>https://symfony.com/doc', 5));
        $this->assertSame("a<info>b\n</info>https://symfony.com/doc", $wrapper->wrap('a<info>b</info>https://symfony.com/doc', 5));
        $this->assertSame("See\nhttps://symfony.com/doc\n\nfor more", $wrapper->wrap("See https://symfony.com/doc\n\nfor more", 10));
    }

    public function testWrapKeepsTheWholeMessageOfMalformedUtf8()
    {
        $text = "Cannot read the log file: \xB3 check the permissions";

        $wrapped = (new OutputWrapper())->wrap($text, 20);

        $this->assertNotSame($text, $wrapped);
        $this->assertSame(str_replace([' ', "\xB3"], ['', "\u{FFFD}"], $text), str_replace(["\n", ' '], '', $wrapped));
    }

    public static function textProvider(): iterable
    {
        $baseTextWithUtf8AndUrl = 'Árvíztűrőtükörfúrógép https://github.com/symfony/symfony Lorem ipsum <comment>dolor</comment> sit amet, consectetur adipiscing elit. Praesent vestibulum nulla quis urna maximus porttitor. Donec ullamcorper risus at <error>libero ornare</error> efficitur.';

        yield 'Default URL cut' => [
            $baseTextWithUtf8AndUrl,
            20,
            false,
            <<<'EOS'
                Árvíztűrőtükörfúrógé
                p
                https://github.com/symfony/symfony
                Lorem ipsum <comment>dolor</comment>
                sit amet,
                consectetur
                adipiscing elit.
                Praesent vestibulum
                nulla quis urna
                maximus porttitor.
                Donec ullamcorper
                risus at <error>libero
                ornare</error> efficitur.
                EOS,
        ];

        yield 'Allow URL cut' => [
            $baseTextWithUtf8AndUrl,
            20,
            true,
            <<<'EOS'
                Árvíztűrőtükörfúrógé
                p
                https://github.com/s
                ymfony/symfony Lorem
                ipsum <comment>dolor</comment> sit
                amet, consectetur
                adipiscing elit.
                Praesent vestibulum
                nulla quis urna
                maximus porttitor.
                Donec ullamcorper
                risus at <error>libero
                ornare</error> efficitur.
                EOS,
        ];

        yield 'Width above the PCRE compiled-size limit' => [
            $baseTextWithUtf8AndUrl,
            150,
            false,
            <<<'EOS'
                Árvíztűrőtükörfúrógép https://github.com/symfony/symfony Lorem ipsum <comment>dolor</comment> sit amet, consectetur adipiscing elit. Praesent vestibulum nulla quis urna
                maximus porttitor. Donec ullamcorper risus at <error>libero ornare</error> efficitur.
                EOS,
        ];

        yield 'Width above the quantifier limit' => [
            $baseTextWithUtf8AndUrl,
            100000,
            false,
            $baseTextWithUtf8AndUrl,
        ];

        yield 'Width above the PCRE compiled-size limit with URL cut' => [
            $baseTextWithUtf8AndUrl,
            150,
            true,
            <<<'EOS'
                Árvíztűrőtükörfúrógép https://github.com/symfony/symfony Lorem ipsum <comment>dolor</comment> sit amet, consectetur adipiscing elit. Praesent vestibulum nulla quis urna
                maximus porttitor. Donec ullamcorper risus at <error>libero ornare</error> efficitur.
                EOS,
        ];
    }
}
