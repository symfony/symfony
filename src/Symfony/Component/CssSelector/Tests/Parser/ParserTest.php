<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Tests\Parser;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\CssSelector\Exception\SyntaxErrorException;
use Symfony\Component\CssSelector\Node\FunctionNode;
use Symfony\Component\CssSelector\Node\SelectorNode;
use Symfony\Component\CssSelector\Parser\Parser;
use Symfony\Component\CssSelector\Parser\Token;

class ParserTest extends TestCase
{
    #[DataProvider('getParserTestData')]
    public function testParser($source, $representation)
    {
        $parser = new Parser();

        $this->assertEquals($representation, array_map(static fn (SelectorNode $node) => (string) $node->getTree(), $parser->parse($source)));
    }

    #[DataProvider('getParserExceptionTestData')]
    public function testParserException($source, $message)
    {
        $parser = new Parser();

        try {
            $parser->parse($source);
            $this->fail('Parser should throw a SyntaxErrorException.');
        } catch (SyntaxErrorException $e) {
            $this->assertEquals($message, $e->getMessage());
        }
    }

    #[DataProvider('getPseudoElementsTestData')]
    public function testPseudoElements($source, $element, $pseudo)
    {
        $parser = new Parser();
        $selectors = $parser->parse($source);
        $this->assertCount(1, $selectors);

        /** @var SelectorNode $selector */
        $selector = $selectors[0];
        $this->assertEquals($element, (string) $selector->getTree());
        $this->assertEquals($pseudo, (string) $selector->getPseudoElement());
    }

    #[DataProvider('getSpecificityTestData')]
    public function testSpecificity($source, $value)
    {
        $parser = new Parser();
        $selectors = $parser->parse($source);
        $this->assertCount(1, $selectors);

        /** @var SelectorNode $selector */
        $selector = $selectors[0];
        $this->assertEquals($value, $selector->getSpecificity()->getValue());
    }

    public function testParseLongChainOfPseudoClasses()
    {
        $this->expectException(SyntaxErrorException::class);

        (new Parser())->parse('a'.str_repeat(':b:scope', 2000));
    }

    #[DataProvider('getParseSeriesTestData')]
    public function testParseSeries($series, $a, $b)
    {
        $parser = new Parser();
        $selectors = $parser->parse(\sprintf(':nth-child(%s)', $series));
        $this->assertCount(1, $selectors);

        /** @var FunctionNode $function */
        $function = $selectors[0]->getTree();
        $this->assertEquals([$a, $b], Parser::parseSeries($function->getArguments()));
    }

    #[DataProvider('getParseSeriesExceptionTestData')]
    public function testParseSeriesException($series)
    {
        $parser = new Parser();
        $selectors = $parser->parse(\sprintf(':nth-child(%s)', $series));
        $this->assertCount(1, $selectors);

        /** @var FunctionNode $function */
        $function = $selectors[0]->getTree();
        $this->expectException(SyntaxErrorException::class);
        Parser::parseSeries($function->getArguments());
    }

    #[DataProvider('provideSelectorsAtThePartLimit')]
    public function testParseSelectorsAtThePartLimit(string $source, int $count)
    {
        $this->assertCount($count, (new Parser())->parse($source));
    }

    #[DataProvider('provideSelectorsOverThePartLimit')]
    public function testParseSelectorsOverThePartLimit(string $source)
    {
        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage('CSS selectors cannot have more than 512 simple selectors and combinators.');

        (new Parser())->parse($source);
    }

    public static function provideSelectorsAtThePartLimit(): iterable
    {
        yield ['a'.str_repeat('.b', 511), 1];
        yield [str_repeat('.b', 512), 1];
        yield [str_repeat('a>', 255).'a.b', 1];
        yield ['a'.str_repeat(':not(.b)', 255).'.b', 1];
        yield [implode(', ', array_fill(0, 3, 'a'.str_repeat('.b', 511))), 3];
        yield ['a'.str_repeat(':is(b, c)', 170).'.b', 1];
        yield ['a'.str_repeat(':has(> b)', 255).'.b', 1];
    }

    public static function provideSelectorsOverThePartLimit(): iterable
    {
        yield ['a'.str_repeat('.b', 512)];
        yield [str_repeat('.b', 513)];
        yield [str_repeat('a ', 256).'a'];
        yield ['a'.str_repeat(':not(.b)', 256)];
        yield ['a, a'.str_repeat('.b', 512)];
        yield ['a'.str_repeat(':is(b, c)', 171)];
        yield ['a:where('.str_repeat('b ', 256).'c)'];
        yield ['a'.str_repeat(':has(> b)', 256)];
    }

    public static function getParserTestData()
    {
        return [
            ['*', ['Element[*]']],
            ['*|*', ['Element[*]']],
            ['*|foo', ['Element[foo]']],
            ['foo|*', ['Element[foo|*]']],
            ['foo|bar', ['Element[foo|bar]']],
            ['#foo#bar', ['Hash[Hash[Element[*]#foo]#bar]']],
            ['div>.foo', ['CombinedSelector[Element[div] > Class[Element[*].foo]]']],
            ['div> .foo', ['CombinedSelector[Element[div] > Class[Element[*].foo]]']],
            ['div >.foo', ['CombinedSelector[Element[div] > Class[Element[*].foo]]']],
            ['div > .foo', ['CombinedSelector[Element[div] > Class[Element[*].foo]]']],
            ["div \n>  \t \t .foo", ['CombinedSelector[Element[div] > Class[Element[*].foo]]']],
            ['td.foo,.bar', ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ['td.foo, .bar', ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ["td.foo\t\r\n\f ,\t\r\n\f .bar", ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ['td.foo,.bar', ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ['td.foo, .bar', ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ["td.foo\t\r\n\f ,\t\r\n\f .bar", ['Class[Element[td].foo]', 'Class[Element[*].bar]']],
            ['div, td.foo, div.bar span', ['Element[div]', 'Class[Element[td].foo]', 'CombinedSelector[Class[Element[div].bar] <followed> Element[span]]']],
            ['div > p', ['CombinedSelector[Element[div] > Element[p]]']],
            ['td:first', ['Pseudo[Element[td]:first]']],
            ['td :first', ['CombinedSelector[Element[td] <followed> Pseudo[Element[*]:first]]']],
            ['a[name]', ['Attribute[Element[a][name]]']],
            ["a[ name\t]", ['Attribute[Element[a][name]]']],
            ['a [name]', ['CombinedSelector[Element[a] <followed> Attribute[Element[*][name]]]']],
            ['[name="foo"]', ["Attribute[Element[*][name = 'foo']]"]],
            ["[name='foo[1]']", ["Attribute[Element[*][name = 'foo[1]']]"]],
            ["[name='foo[0][bar]']", ["Attribute[Element[*][name = 'foo[0][bar]']]"]],
            ['a[rel="include"]', ["Attribute[Element[a][rel = 'include']]"]],
            ['a[rel = include]', ["Attribute[Element[a][rel = 'include']]"]],
            ['a[rel="include" i]', ["Attribute[Element[a][rel = 'include' i]]"]],
            ['a[rel="include"i]', ["Attribute[Element[a][rel = 'include' i]]"]],
            ['a[rel=include I ]', ["Attribute[Element[a][rel = 'include' i]]"]],
            ['a[rel=i]', ["Attribute[Element[a][rel = 'i']]"]],
            ['a[rel="include" s]', ["Attribute[Element[a][rel = 'include']]"]],
            ["a[hreflang |= 'en']", ["Attribute[Element[a][hreflang |= 'en']]"]],
            ['a[hreflang|=en]', ["Attribute[Element[a][hreflang |= 'en']]"]],
            ['div:nth-child(10)', ["Function[Element[div]:nth-child(['10'])]"]],
            [':nth-child(2n+2)', ["Function[Element[*]:nth-child(['2', 'n', '+2'])]"]],
            ['div:nth-of-type(10)', ["Function[Element[div]:nth-of-type(['10'])]"]],
            ['div div:nth-of-type(10) .aclass', ["CombinedSelector[CombinedSelector[Element[div] <followed> Function[Element[div]:nth-of-type(['10'])]] <followed> Class[Element[*].aclass]]"]],
            ['label:only', ['Pseudo[Element[label]:only]']],
            ['a:lang(fr)', ["Function[Element[a]:lang(['fr'])]"]],
            ['div:contains("foo")', ["Function[Element[div]:contains(['foo'])]"]],
            ['div#foobar', ['Hash[Element[div]#foobar]']],
            ['div:not(div.foo)', ['Negation[Element[div]:not(Class[Element[div].foo])]']],
            ['div:not( .foo )', ['Negation[Element[div]:not(Class[Element[*].foo])]']],
            ['div:not(.foo, #bar)', ['Negation[Element[div]:not(Matching[Element[*]:is(Selector[Class[Element[*].foo]], Selector[Hash[Element[*]#bar]])])]']],
            ['div:not(.foo > a)', ['Negation[Element[div]:not(Matching[Element[*]:is(Selector[CombinedSelector[Class[Element[*].foo] > Element[a]]])])]']],
            ['div:not(:not(.foo))', ['Negation[Element[div]:not(Negation[Element[*]:not(Class[Element[*].foo])])]']],
            ['div:has(div.foo)', ['Relation[Element[div]:has(Selector[Class[Element[div].foo]])]']],
            ['div:has([type=text])', ["Relation[Element[div]:has(Selector[Attribute[Element[*][type = 'text']]])]"]],
            ['div:has(div span)', ['Relation[Element[div]:has(Selector[CombinedSelector[Element[div] <followed> Element[span]]])]']],
            ['div:has(div > span)', ['Relation[Element[div]:has(Selector[CombinedSelector[Element[div] > Element[span]]])]']],
            ['div:has(:hover)', ['Relation[Element[div]:has(Selector[Pseudo[Element[*]:hover]])]']],
            ['div:has(div + p > a)', ['Relation[Element[div]:has(Selector[CombinedSelector[CombinedSelector[Element[div] + Element[p]] > Element[a]]])]']],
            ['div:has(.a, .b)', ['Relation[Element[div]:has(Selector[Class[Element[*].a]], Selector[Class[Element[*].b]])]']],
            ['div:has(> .a, + .b)', ['Relation[Element[div]:has(> Selector[Class[Element[*].a]], + Selector[Class[Element[*].b]])]']],
            ['div:has(:scope > a)', ['Relation[Element[div]:has(Selector[CombinedSelector[Pseudo[Element[*]:scope] > Element[a]]])]']],
            ['div:has(> :scope a)', ['Relation[Element[div]:has(> Selector[CombinedSelector[Pseudo[Element[*]:scope] <followed> Element[a]]])]']],
            ['td ~ th', ['CombinedSelector[Element[td] ~ Element[th]]']],
            ['.foo[data-bar][data-baz=0]', ["Attribute[Attribute[Class[Element[*].foo][data-bar]][data-baz = '0']]"]],
            ['div#foo\.bar', ['Hash[Element[div]#foo.bar]']],
            ['div.w-1\/3', ['Class[Element[div].w-1/3]']],
            ['#test\:colon', ['Hash[Element[*]#test:colon]']],
            [".a\xc1b", ["Class[Element[*].a\xc1b]"]],
            // unicode escape: \22 == "
            ['*[aval="\'\22\'"]', ['Attribute[Element[*][aval = \'\'"\'\']]']],
            ['*[aval="\'\22 2\'"]', ['Attribute[Element[*][aval = \'\'"2\'\']]']],
            // unicode escape: \20 ==  (space)
            ['*[aval="\'\20  \'"]', ['Attribute[Element[*][aval = \'\'  \'\']]']],
            ["*[aval=\"'\\20\r\n '\"]", ['Attribute[Element[*][aval = \'\'  \'\']]']],
            [':scope > foo', ['CombinedSelector[Pseudo[Element[*]:scope] > Element[foo]]']],
            [':scope > foo bar > div', ['CombinedSelector[CombinedSelector[CombinedSelector[Pseudo[Element[*]:scope] > Element[foo]] <followed> Element[bar]] > Element[div]]']],
            [':scope > #foo #bar', ['CombinedSelector[CombinedSelector[Pseudo[Element[*]:scope] > Hash[Element[*]#foo]] <followed> Hash[Element[*]#bar]]']],
            [':scope', ['Pseudo[Element[*]:scope]']],
            ['foo bar, :scope > div', ['CombinedSelector[Element[foo] <followed> Element[bar]]', 'CombinedSelector[Pseudo[Element[*]:scope] > Element[div]]']],
            ['foo bar,:scope > div', ['CombinedSelector[Element[foo] <followed> Element[bar]]', 'CombinedSelector[Pseudo[Element[*]:scope] > Element[div]]']],
            ['div:is(.foo, #bar)', ['Matching[Element[div]:is(Selector[Class[Element[*].foo]], Selector[Hash[Element[*]#bar]])]']],
            [':is(:hover, :visited)', ['Matching[Element[*]:is(Selector[Pseudo[Element[*]:hover]], Selector[Pseudo[Element[*]:visited]])]']],
            ['div:where(.foo, #bar)', ['SpecificityAdjustment[Element[div]:where(Selector[Class[Element[*].foo]], Selector[Hash[Element[*]#bar]])]']],
            [':where(:hover, :visited)', ['SpecificityAdjustment[Element[*]:where(Selector[Pseudo[Element[*]:hover]], Selector[Pseudo[Element[*]:visited]])]']],
            ['div:is(.foo, ::before)', ['Matching[Element[div]:is(Selector[Class[Element[*].foo]])]']],
            ['div:where(::after)', ['SpecificityAdjustment[Element[div]:where()]']],
            [':SCOPE > foo', ['CombinedSelector[Pseudo[Element[*]:scope] > Element[foo]]']],
            ['foo:scope:hover:scope', ['Pseudo[Pseudo[Pseudo[Element[foo]:scope]:hover]:scope]']],
            ['a /*/ b', ['Element[a]']],
            ['div /* c */ > p', ['CombinedSelector[Element[div] > Element[p]]']],
            ['td /* c */ ~ /* c */ th', ['CombinedSelector[Element[td] ~ Element[th]]']],
            [':nth-child(2n /* c */ +1)', ["Function[Element[*]:nth-child(['2', 'n', '+1'])]"]],
        ];
    }

    public static function getParserExceptionTestData()
    {
        return [
            ['attributes(href)/html/body/a', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '(', 10))->getMessage()],
            ['attributes(href)', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '(', 10))->getMessage()],
            ['html/body/a', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '/', 4))->getMessage()],
            [' ', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_FILE_END, '', 1))->getMessage()],
            ['div, ', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_FILE_END, '', 5))->getMessage()],
            [' , div', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, ',', 1))->getMessage()],
            ['p, , div', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, ',', 3))->getMessage()],
            ['div > ', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_FILE_END, '', 6))->getMessage()],
            ['  > div', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '>', 2))->getMessage()],
            ['foo|#bar', SyntaxErrorException::unexpectedToken('identifier or "*"', new Token(Token::TYPE_HASH, 'bar', 4))->getMessage()],
            ['#.foo', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '#', 0))->getMessage()],
            ['.#foo', SyntaxErrorException::unexpectedToken('identifier', new Token(Token::TYPE_HASH, 'foo', 1))->getMessage()],
            [':#foo', SyntaxErrorException::unexpectedToken('identifier', new Token(Token::TYPE_HASH, 'foo', 1))->getMessage()],
            ['[*]', SyntaxErrorException::unexpectedToken('"|"', new Token(Token::TYPE_DELIMITER, ']', 2))->getMessage()],
            ['[foo|]', SyntaxErrorException::unexpectedToken('identifier', new Token(Token::TYPE_DELIMITER, ']', 5))->getMessage()],
            ['[#]', SyntaxErrorException::unexpectedToken('identifier or "*"', new Token(Token::TYPE_DELIMITER, '#', 1))->getMessage()],
            ['[foo=#]', SyntaxErrorException::unexpectedToken('string or identifier', new Token(Token::TYPE_DELIMITER, '#', 5))->getMessage()],
            [':nth-child()', SyntaxErrorException::unexpectedToken('at least one argument', new Token(Token::TYPE_DELIMITER, ')', 11))->getMessage()],
            ['[href]a', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_IDENTIFIER, 'a', 6))->getMessage()],
            ['[rel:stylesheet]', SyntaxErrorException::unexpectedToken('operator', new Token(Token::TYPE_DELIMITER, ':', 4))->getMessage()],
            ['[rel=stylesheet', SyntaxErrorException::unexpectedToken('"]"', new Token(Token::TYPE_FILE_END, '', 15))->getMessage()],
            ['[rel="stylesheet" x]', SyntaxErrorException::unexpectedToken('"]"', new Token(Token::TYPE_IDENTIFIER, 'x', 18))->getMessage()],
            ['[rel="stylesheet" i s]', SyntaxErrorException::unexpectedToken('"]"', new Token(Token::TYPE_IDENTIFIER, 's', 20))->getMessage()],
            ['[rel i]', SyntaxErrorException::unexpectedToken('operator', new Token(Token::TYPE_IDENTIFIER, 'i', 5))->getMessage()],
            [':lang(fr', SyntaxErrorException::unexpectedToken('an argument', new Token(Token::TYPE_FILE_END, '', 8))->getMessage()],
            [':contains("foo', SyntaxErrorException::unclosedString(10)->getMessage()],
            ['foo!', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, '!', 3))->getMessage()],
            [':scope > div :scope header', SyntaxErrorException::notAtTheStartOfASelector('scope')->getMessage()],
            [':not()', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, ')', 5))->getMessage()],
            [':not(a, )', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, ')', 8))->getMessage()],
            [':not(, a)', SyntaxErrorException::unexpectedToken('selector', new Token(Token::TYPE_DELIMITER, ',', 5))->getMessage()],
            [':not(a, b', SyntaxErrorException::unexpectedToken('")"', new Token(Token::TYPE_FILE_END, '', 9))->getMessage()],
            [':not(a, ::before)', SyntaxErrorException::pseudoElementFound('before', 'inside :not()')->getMessage()],
            ['div:has("foo")', SyntaxErrorException::unexpectedToken('an argument', new Token(Token::TYPE_STRING, 'foo', 9))->getMessage()],
            ['div:has(123)', SyntaxErrorException::unexpectedToken('an argument', new Token(Token::TYPE_NUMBER, '123', 8))->getMessage()],
            ['div:has(::before)', SyntaxErrorException::pseudoElementFound('before', 'inside :has()')->getMessage()],
            ['div:has(a::after)', SyntaxErrorException::pseudoElementFound('after', 'inside :has()')->getMessage()],
            ['div:has(> ::before)', SyntaxErrorException::pseudoElementFound('before', 'inside :has()')->getMessage()],
            ['div > :SCOPE', SyntaxErrorException::notAtTheStartOfASelector('scope')->getMessage()],
            ['div *:scope', SyntaxErrorException::notAtTheStartOfASelector('scope')->getMessage()],
        ];
    }

    public function testHasNestingDepthLimit()
    {
        $parser = new Parser();
        $property = new \ReflectionProperty(Parser::class, 'hasNestingDepth');
        $property->setValue($parser, 16);

        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage(SyntaxErrorException::nestedHas()->getMessage());

        $parser->parse(':has(a)');
    }

    public function testHasNestingWithinLimitIsAccepted()
    {
        $parser = new Parser();
        $property = new \ReflectionProperty(Parser::class, 'hasNestingDepth');
        $property->setValue($parser, 15);

        $this->assertCount(1, $parser->parse(':has(a)'));
        $this->assertSame(15, $property->getValue($parser));
    }

    #[DataProvider('getNestedMatchingData')]
    public function testMatchingNestingDepthLimit(int $depth, string $selector, string $message)
    {
        $parser = new Parser();
        $property = new \ReflectionProperty(Parser::class, 'nestingDepth');
        $property->setValue($parser, $depth);

        $this->expectException(SyntaxErrorException::class);
        $this->expectExceptionMessage($message);

        $parser->parse($selector);
    }

    public static function getNestedMatchingData(): iterable
    {
        yield 'is at the limit' => [16, ':is(a)', 'Got too deeply nested :is().'];
        yield 'where at the limit' => [16, ':where(a)', 'Got too deeply nested :where().'];
        yield 'where nested in is' => [15, 'div:is(:where(a))', 'Got too deeply nested :where().'];
        yield 'not at the limit' => [16, ':not(a)', 'Got too deeply nested :not().'];
        yield 'not nested in not' => [15, ':not(:not(a))', 'Got too deeply nested :not().'];
    }

    public function testMatchingNestingWithinLimitIsAccepted()
    {
        $parser = new Parser();
        $property = new \ReflectionProperty(Parser::class, 'nestingDepth');
        $property->setValue($parser, 15);

        $this->assertCount(1, $parser->parse(':is(:where)'));
        $this->assertSame(15, $property->getValue($parser));
    }

    #[DataProvider('getDeeplyNestedSelectorData')]
    public function testDeeplyNestedSelectorsAreRejected(string $selector)
    {
        $this->expectException(SyntaxErrorException::class);

        (new Parser())->parse($selector);
    }

    public static function getDeeplyNestedSelectorData(): iterable
    {
        yield 'nested is' => [str_repeat(':is(', 100).'a'.str_repeat(')', 100)];
        yield 'nested where' => [':where('.str_repeat(':is(', 100).'a'.str_repeat(')', 100).')'];
        yield 'nested not' => [str_repeat(':not(', 100).'a'.str_repeat(')', 100)];
        yield 'nested is in not' => [str_repeat(':not(:is(', 100).'a'.str_repeat('))', 100)];
    }

    public static function getPseudoElementsTestData()
    {
        return [
            ['foo', 'Element[foo]', ''],
            ['*', 'Element[*]', ''],
            [':empty', 'Pseudo[Element[*]:empty]', ''],
            [':BEfore', 'Element[*]', 'before'],
            [':aftER', 'Element[*]', 'after'],
            [':First-Line', 'Element[*]', 'first-line'],
            [':First-Letter', 'Element[*]', 'first-letter'],
            ['::befoRE', 'Element[*]', 'before'],
            ['::AFter', 'Element[*]', 'after'],
            ['::firsT-linE', 'Element[*]', 'first-line'],
            ['::firsT-letteR', 'Element[*]', 'first-letter'],
            ['::Selection', 'Element[*]', 'selection'],
            ['foo:after', 'Element[foo]', 'after'],
            ['foo::selection', 'Element[foo]', 'selection'],
            ['lorem#ipsum ~ a#b.c[href]:empty::selection', 'CombinedSelector[Hash[Element[lorem]#ipsum] ~ Pseudo[Attribute[Class[Hash[Element[a]#b].c][href]]:empty]]', 'selection'],
            ['video::-webkit-media-controls', 'Element[video]', '-webkit-media-controls'],
        ];
    }

    public static function getSpecificityTestData()
    {
        return [
            ['*', 0],
            [' foo', 1],
            [':empty ', 10],
            [':before', 1],
            ['*:before', 1],
            [':nth-child(2)', 10],
            ['.bar', 10],
            ['[baz]', 10],
            ['[baz="4"]', 10],
            ['[baz^="4"]', 10],
            ['#lipsum', 100],
            [':not(*)', 0],
            [':not(foo)', 1],
            [':not(.foo)', 10],
            [':not([foo])', 10],
            [':not(:empty)', 10],
            [':not(#foo)', 100],
            [':not(#foo, :empty, foo)', 100],
            [':not(foo .bar)', 11],
            [':not(:not(.foo))', 10],
            ['foo:empty', 11],
            ['foo:before', 2],
            ['foo::before', 2],
            ['foo:empty::before', 12],
            ['#lorem + foo#ipsum:first-child > bar:first-line', 213],
            [':is(*)', 0],
            [':is(foo)', 1],
            [':is(.foo)', 10],
            [':is(#foo)', 100],
            [':is(#foo, :empty, foo)', 100],
            [':is(::before)', 0],
            ['#foo:is(#bar:empty)', 210],
            [':where(*)', 0],
            [':where(foo)', 0],
            [':where(.foo)', 0],
            [':where(#foo)', 0],
            [':where(#foo, :empty, foo)', 0],
            ['#foo:where(#bar:empty)', 100],
            [':has(*)', 0],
            [':has(.foo)', 10],
            [':has(#foo)', 100],
            [':has(.foo, #foo)', 100],
            [':has(#foo, :empty, foo)', 100],
            ['#foo:has(#bar:empty)', 210],
        ];
    }

    public static function getParseSeriesTestData()
    {
        return [
            ['1n+3', 1, 3],
            ['1n +3', 1, 3],
            ['1n + 3', 1, 3],
            ['1n+ 3', 1, 3],
            ['1n-3', 1, -3],
            ['1n -3', 1, -3],
            ['1n - 3', 1, -3],
            ['1n- 3', 1, -3],
            ['n-5', 1, -5],
            ['odd', 2, 1],
            ['even', 2, 0],
            ['3n', 3, 0],
            ['n', 1, 0],
            ['+n', 1, 0],
            ['-n', -1, 0],
            ['5', 0, 5],
            ['ODD', 2, 1],
            ['Even', 2, 0],
            ['2N+1', 2, 1],
            ['-N+3', -1, 3],
            ['0n+1', 0, 1],
            ['0n', 0, 0],
        ];
    }

    public static function getParseSeriesExceptionTestData()
    {
        return [
            ['foo'],
            ['n+'],
        ];
    }
}
