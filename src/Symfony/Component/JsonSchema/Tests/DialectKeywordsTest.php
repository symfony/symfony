<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonSchema\DialectKeywords;

class DialectKeywordsTest extends TestCase
{
    #[DataProvider('provideSchemas')]
    public function testEnumKeepsNullWhenTheSchemaAllowsIt(array $schema, array $expectedEnum)
    {
        $this->assertSame($expectedEnum, DialectKeywords::enum($schema, ['a', 'b'])['enum']);
    }

    public static function provideSchemas(): iterable
    {
        yield 'unconstrained' => [[], ['a', 'b', null]];
        yield 'annotations only' => [['title' => 'Code', 'default' => 'a', 'description' => 'An arbitrary value.', 'readOnly' => true], ['a', 'b', null]];
        yield 'keywords for other types' => [['format' => 'uuid', 'minLength' => 1, 'x-kind' => 'code'], ['a', 'b', null]];
        yield 'reference' => [['$ref' => '#/$defs/Code'], ['a', 'b']];
        yield 'not nullable' => [['type' => 'string'], ['a', 'b']];
        yield 'type union' => [['type' => ['string', 'null']], ['a', 'b', null]];
        yield 'nullable flag' => [['type' => 'string', 'nullable' => true], ['a', 'b', null]];
        yield 'anyOf branch' => [['anyOf' => [['$ref' => '#/$defs/Code'], ['type' => 'null']]], ['a', 'b', null]];
        yield 'true anyOf branch' => [['anyOf' => [['type' => 'string'], true]], ['a', 'b', null]];
        yield 'false anyOf branch' => [['anyOf' => [['type' => 'string'], false]], ['a', 'b']];
        yield 'unconstrained anyOf branch' => [['anyOf' => [['type' => 'string'], []]], ['a', 'b', null]];
    }

    #[DataProvider('provideSchemasWithoutNull')]
    public function testWithoutNullRestrictsTheSchema(array $schema, array $expected)
    {
        $this->assertSame($expected, DialectKeywords::withoutNull($schema));
    }

    public static function provideSchemasWithoutNull(): iterable
    {
        yield 'unconstrained' => [[], ['not' => ['enum' => [null]]]];
        yield 'annotations only' => [
            ['title' => 'Code', 'description' => 'An arbitrary value.', 'default' => 'a', 'deprecated' => false, 'readOnly' => true, 'writeOnly' => false, 'example' => 'a', 'examples' => ['a'], '$comment' => 'Generated'],
            ['title' => 'Code', 'description' => 'An arbitrary value.', 'default' => 'a', 'deprecated' => false, 'readOnly' => true, 'writeOnly' => false, 'example' => 'a', 'examples' => ['a'], '$comment' => 'Generated', 'not' => ['enum' => [null]]],
        ];
        yield 'keywords for other types' => [['format' => 'uuid', 'minLength' => 1, 'x-kind' => 'code'], ['format' => 'uuid', 'minLength' => 1, 'x-kind' => 'code', 'not' => ['enum' => [null]]]];
        yield 'reference' => [['$ref' => '#/$defs/Code'], ['$ref' => '#/$defs/Code']];
        yield 'not nullable' => [['type' => 'string'], ['type' => 'string']];
        yield 'type union' => [['type' => ['string', 'null']], ['type' => 'string']];
        yield 'nullable flag' => [['type' => 'string', 'nullable' => true], ['type' => 'string']];
        yield 'anyOf branch' => [['anyOf' => [['$ref' => '#/$defs/Code'], ['type' => 'null']]], ['anyOf' => [['$ref' => '#/$defs/Code']]]];
        yield 'true anyOf branch' => [['anyOf' => [['type' => 'string'], true]], ['anyOf' => [['type' => 'string'], ['not' => ['enum' => [null]]]]]];
        yield 'false anyOf branch' => [['anyOf' => [['type' => 'string'], false]], ['anyOf' => [['type' => 'string']]]];
        yield 'unconstrained anyOf branch' => [['anyOf' => [['type' => 'string'], []]], ['anyOf' => [['type' => 'string'], ['not' => ['enum' => [null]]]]]];
        yield 'enum' => [['enum' => ['a', null]], ['enum' => ['a']]];
        yield 'null const' => [['const' => null], ['enum' => []]];
        yield 'only null' => [['type' => 'null'], ['enum' => []]];
    }
}
