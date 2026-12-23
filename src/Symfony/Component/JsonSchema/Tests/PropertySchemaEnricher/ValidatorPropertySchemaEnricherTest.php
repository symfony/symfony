<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\PropertySchemaEnricher;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\SchemaGenerator;
use Symfony\Component\JsonSchema\Tests\Fixtures\CodeConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\NestedConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\ValueConstraints;
use Symfony\Component\TypeInfo\Type;

class ValidatorPropertySchemaEnricherTest extends TestCase
{
    #[DataProvider('provideNestedConstraints')]
    public function testNestedConstraints(string $property, array $expected, ?Dialect $dialect = null)
    {
        $this->assertPropertySchema($expected, NestedConstraints::class, $property, $dialect);
    }

    public static function provideNestedConstraints(): iterable
    {
        yield 'All on a list' => ['tags', ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10]]];
        yield 'All on a map' => ['ratingsByReviewer', ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5]]];
        yield 'All rejecting null items' => ['aliases', ['type' => ['array', 'null'], 'items' => ['type' => 'string']]];
        yield 'All rejecting null items with the nullable flag' => ['aliases', ['type' => 'array', 'items' => ['type' => 'string'], 'nullable' => true], Dialect::openApi30()];
        yield 'All on references' => ['authors', ['type' => 'array', 'items' => ['$ref' => '#/$defs/Author']]];
        yield 'All adding a keyword next to a reference' => ['blankAuthors', ['type' => 'array', 'items' => ['$ref' => '#/$defs/Author', 'enum' => ['']]]];
        yield 'All adding a keyword next to a reference without reference siblings' => ['blankAuthors', ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Author']], 'enum' => ['']]], Dialect::openApi30()];
        yield 'All in All adding a keyword next to a reference without reference siblings' => ['blankAuthorGroups', ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['allOf' => [['$ref' => '#/components/schemas/Author']], 'enum' => ['']]]], Dialect::openApi30()];
        yield 'All on an open shape' => ['openShape', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => ['type' => 'string', 'maxLength' => 10]]];
        yield 'All in All' => ['matrix', ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]]]];
        yield 'All on a sealed shape' => ['sealedShape', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false]];
        yield 'AtLeastOneOf' => ['handle', ['type' => 'string', 'anyOf' => [['maxLength' => 3], ['anyOf' => [['format' => 'email'], ['const' => '']]]]]];
        yield 'AtLeastOneOf with a constraint that cannot be described' => ['undescribableHandle', ['type' => 'string']];
        yield 'AtLeastOneOf with a constraint of another group' => ['groupedAtLeastOneOf', ['type' => ['integer', 'null'], 'anyOf' => [['minimum' => 1]]]];
        yield 'AtLeastOneOf rejecting null with the nullable flag' => ['optionalHandle', ['type' => 'string', 'nullable' => true, 'anyOf' => [['type' => 'string'], ['anyOf' => [['format' => 'email'], ['enum' => ['']]]]]], Dialect::openApi30()];
        yield 'AtLeastOneOf of values with the nullable flag' => ['eitherValue', ['type' => 'string', 'nullable' => true, 'anyOf' => [['enum' => ['x', null]], ['enum' => ['y', null]]]], Dialect::openApi30()];
        yield 'AtLeastOneOf adding a type with the nullable flag' => ['typedAuthor', ['allOf' => [['$ref' => '#/components/schemas/Author']], 'nullable' => true, 'anyOf' => [['nullable' => true, 'type' => 'string'], ['nullable' => true, 'type' => 'integer']]], Dialect::openApi30()];
        yield 'AtLeastOneOf with a constraint that has no constraint of the group' => ['emptyAtLeastOneOf', ['type' => 'string']];
        yield 'AtLeastOneOf on a map' => ['mapAtLeastOneOf', ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'anyOf' => [['additionalProperties' => ['exclusiveMinimum' => 0]], ['minProperties' => 2]]]];
        yield 'Collection on a map' => ['address', [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'street' => ['type' => 'string', 'minLength' => 3],
                'city' => ['type' => 'string', 'maxLength' => 50],
                'zip' => ['type' => 'string', 'maxLength' => 10],
            ],
            'required' => ['street', 'city'],
        ]];
        yield 'Collection allowing extra and missing fields' => ['openCollection', ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string'], 'properties' => ['label' => ['type' => 'string', 'maxLength' => 5]]]];
        yield 'Collection on a sealed shape' => ['shapeCollection', ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 1], 'nickname' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false]];
        yield 'Collection on a list' => ['listCollection', ['type' => 'array', 'items' => ['type' => 'string']]];
        yield 'Collection on an array without key type' => ['untypedCollection', ['type' => 'array', 'items' => new \ArrayObject()]];
        yield 'All in Collection' => ['nestedCollection', ['type' => 'object', 'additionalProperties' => false, 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 3]]], 'required' => ['tags']]];
        yield 'Collection adding a keyword next to a reference without reference siblings' => ['referenceCollection', ['type' => 'object', 'properties' => ['author' => ['allOf' => [['$ref' => '#/components/schemas/Author']], 'enum' => []]], 'required' => ['author'], 'additionalProperties' => false], Dialect::openApi30()];
        yield 'Type on mixed' => ['anything', ['type' => ['string', 'null']]];
        yield 'Type on mixed with the nullable flag' => ['anything', ['type' => 'string', 'nullable' => true], Dialect::openApi30()];
        yield 'Type union on mixed' => ['intOrString', ['type' => ['integer', 'string', 'null']]];
        yield 'Type union on mixed without type unions' => ['intOrString', [], Dialect::openApi30()];
        yield 'Type on mixed rejecting null' => ['requiredString', ['not' => ['enum' => [null]], 'type' => 'string']];
        yield 'Type narrowing a number' => ['wholeNumber', ['type' => 'integer']];
        yield 'Type wider than the property' => ['numericInt', ['type' => ['integer', 'null']]];
        yield 'Type of a class' => ['date', []];
        yield 'Type of any object' => ['object', []];
        yield 'Type null' => ['nothing', []];
        yield 'Type that the property does not allow' => ['mismatched', ['type' => 'integer']];
    }

    #[DataProvider('provideValueConstraints')]
    public function testValueConstraints(string $property, array $expected, ?Dialect $dialect = null)
    {
        $this->assertPropertySchema($expected, ValueConstraints::class, $property, $dialect);
    }

    public static function provideValueConstraints(): iterable
    {
        yield 'EqualTo' => ['version', ['type' => 'string', 'const' => 'v1']];
        yield 'EqualTo without const' => ['version', ['type' => 'string', 'enum' => ['v1']], Dialect::openApi30()];
        yield 'EqualTo on a nullable property' => ['optionalVersion', ['type' => ['string', 'null'], 'enum' => ['v1', null]]];
        yield 'EqualTo on a nullable property with the nullable flag' => ['optionalVersion', ['type' => 'string', 'nullable' => true, 'enum' => ['v1', null]], Dialect::openApi30()];
        yield 'IdenticalTo' => ['answer', ['type' => 'integer', 'const' => 3]];
        yield 'EqualTo on a number union' => ['ratio', ['anyOf' => [['type' => 'number'], ['type' => 'integer']], 'const' => 2.5]];
        yield 'EqualTo with a numeric string' => ['numericString', ['type' => 'string']];
        yield 'IdenticalTo with a numeric string' => ['identicalNumericString', ['type' => 'string', 'const' => '5']];
        yield 'EqualTo on a date' => ['date', ['type' => 'string', 'format' => 'date-time']];
        yield 'EqualTo on mixed' => ['loose', []];
        yield 'EqualTo with a property path' => ['comparedToAProperty', ['type' => 'string']];
        yield 'NotEqualTo' => ['username', ['type' => ['string', 'null'], 'not' => ['const' => 'admin']]];
        yield 'NotEqualTo without const' => ['username', ['type' => 'string', 'nullable' => true, 'not' => ['enum' => ['admin']]], Dialect::openApi30()];
        yield 'NotEqualTo with a numeric string' => ['notFive', ['type' => 'string', 'not' => ['const' => '5']]];
        yield 'NotIdenticalTo' => ['divisor', ['type' => 'integer', 'not' => ['const' => 0]]];
        yield 'NotIdenticalTo with an integer on a float' => ['floatDivisor', ['type' => 'number']];
        yield 'NotIdenticalTo with an integer on a number union' => ['numberDivisor', ['anyOf' => [['type' => 'number'], ['type' => 'integer']]]];
        yield 'NotIdenticalTo with a float on an integer' => ['notOne', ['type' => 'integer']];
        yield 'IdenticalTo with an integer on a float' => ['floatAnswer', ['type' => 'number']];
        yield 'IsTrue' => ['termsAccepted', ['type' => 'boolean', 'const' => true]];
        yield 'IsFalse on a nullable property' => ['locked', ['type' => ['boolean', 'null'], 'enum' => [false, null]]];
        yield 'IsTrue on mixed' => ['confirmed', ['enum' => [true, 1, '1', null]]];
        yield 'IsTrue on an integer' => ['enabled', ['type' => 'integer', 'enum' => [true, 1, '1']]];
        yield 'IsFalse on a string' => ['disabled', ['type' => 'string', 'enum' => [false, 0, '0']]];
        yield 'IsNull' => ['legacy', ['type' => ['string', 'null'], 'enum' => [null]]];
        yield 'IsNull with the nullable flag' => ['legacy', ['type' => 'string', 'nullable' => true, 'enum' => [null]], Dialect::openApi30()];
        yield 'IsNull and NotNull' => ['contradiction', ['type' => 'string', 'enum' => []]];
        yield 'Blank' => ['honeypot', ['type' => ['string', 'null'], 'enum' => ['', null]]];
        yield 'Blank on an integer' => ['unset', ['type' => ['integer', 'null'], 'enum' => ['', null]]];
    }

    #[DataProvider('provideCodeConstraints')]
    public function testCodeConstraints(string $property, array $expected)
    {
        $this->assertPropertySchema($expected, CodeConstraints::class, $property, null);
    }

    public static function provideCodeConstraints(): iterable
    {
        yield 'Country' => ['country', ['type' => 'string', 'pattern' => '^([A-Z]{2})?$']];
        yield 'Country with alpha-3 codes' => ['country3', ['type' => ['string', 'null'], 'pattern' => '^([A-Z]{3})?$']];
        yield 'Language' => ['language', ['type' => 'string', 'pattern' => '^([a-z]{2,3})?$']];
        yield 'Language with alpha-3 codes' => ['language3', ['type' => 'string', 'pattern' => '^([a-z]{3})?$']];
        yield 'Currency' => ['currency', ['type' => 'string', 'pattern' => '^([A-Z]{3})?$']];
        yield 'Cidr with IPv4' => ['ipv4Network', ['type' => 'string', 'pattern' => '^(\d{1,3}(\.\d{1,3}){3}/\d+)?$']];
        yield 'Cidr' => ['network', ['type' => 'string', 'pattern' => '^([0-9A-Fa-f:.]+/\d+)?$']];
        yield 'Cidr with a normalizer' => ['normalizedNetwork', ['type' => 'string']];
        yield 'Week' => ['week', ['type' => 'string', 'pattern' => '^(\d{4}-W(0[1-9]|[1-4]\d|5[0-3]))?$']];
    }

    private function assertPropertySchema(array $expected, string $class, string $property, ?Dialect $dialect): void
    {
        $schema = SchemaGenerator::create()->generate(Type::object($class), new Configuration($dialect ?? Dialect::jsonSchema202012()));
        $name = substr($class, strrpos($class, '\\') + 1);

        $this->assertSame(
            json_encode([] === $expected ? new \stdClass() : $expected, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
            json_encode($schema->getDefinitions()[$name]['properties'][$property], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );
    }
}
