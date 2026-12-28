<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyAccess\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\PropertyPath;

class PropertyPathTest extends TestCase
{
    public function testToString()
    {
        $path = new PropertyPath('reference.traversable[index].property');

        $this->assertEquals('reference.traversable[index].property', $path->__toString());
    }

    public function testDotIsRequiredBeforeProperty()
    {
        $this->expectException(InvalidPropertyPathException::class);
        new PropertyPath('[index]property');
    }

    public function testDotCannotBePresentAtTheBeginning()
    {
        $this->expectException(InvalidPropertyPathException::class);
        new PropertyPath('.property');
    }

    public static function providePathsContainingUnexpectedCharacters()
    {
        return [
            ['property.'],
            ['property.['],
            ['property..'],
            ['property['],
            ['property[['],
            ['property[.'],
            ['property[]'],
        ];
    }

    #[DataProvider('providePathsContainingUnexpectedCharacters')]
    public function testUnexpectedCharacters(string $path)
    {
        $this->expectException(InvalidPropertyPathException::class);
        new PropertyPath($path);
    }

    public function testUnexpectedTokenPosition()
    {
        $this->expectException(InvalidPropertyPathException::class);
        $this->expectExceptionMessage('Could not parse property path "foo.bar[baz]qux". Unexpected token "q" at position 12.');

        new PropertyPath('foo.bar[baz]qux');
    }

    public function testLineFeedsAreParsedLikeOtherCharacters()
    {
        $propertyPath = new PropertyPath("foo.bar\nbaz[qux\nquux]");

        $this->assertSame(['foo', "bar\nbaz", "qux\nquux"], $propertyPath->getElements());
    }

    public function testPathCannotBeEmpty()
    {
        $this->expectException(InvalidPropertyPathException::class);
        new PropertyPath('');
    }

    public function testZeroIsValidPropertyPath()
    {
        $propertyPath = new PropertyPath('0');

        $this->assertSame('0', (string) $propertyPath);
    }

    public function testGetParentWithDot()
    {
        $propertyPath = new PropertyPath('grandpa.parent.child');

        $this->assertEquals(new PropertyPath('grandpa.parent'), $propertyPath->getParent());
    }

    public function testGetElementsWithEscapedDot()
    {
        $propertyPath = new PropertyPath('grandpa\.parent.child');

        $this->assertEquals(['grandpa.parent', 'child'], $propertyPath->getElements());
    }

    public function testGetElementsWithEscapedArray()
    {
        $propertyPath = new PropertyPath('grandpa\[parent][child]');

        $this->assertEquals(['grandpa[parent]', 'child'], $propertyPath->getElements());
    }

    public function testGetElementsWithDoubleEscapedDot()
    {
        $propertyPath = new PropertyPath('grandpa\\\.par\ent.\\\child');

        $this->assertEquals(['grandpa\\', 'par\ent', '\\\child'], $propertyPath->getElements());
    }

    public function testGetElementsWithDoubleEscapedArray()
    {
        $propertyPath = new PropertyPath('grandpa\\\[par\ent][\\\child]');

        $this->assertEquals(['grandpa\\', 'par\ent', '\\\child'], $propertyPath->getElements());
    }

    public function testGetParentWithIndex()
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->assertEquals(new PropertyPath('grandpa.parent'), $propertyPath->getParent());
    }

    #[DataProvider('providePathsWithEscapedElements')]
    public function testGetParentWithEscapedElements(string $path, string $parent)
    {
        $propertyPath = new PropertyPath($path);

        $this->assertEquals(new PropertyPath($parent), $propertyPath->getParent());
        $this->assertEquals(new PropertyPath($parent), (new PropertyPath($propertyPath))->getParent());
    }

    public static function providePathsWithEscapedElements(): iterable
    {
        yield ['root.first\.name', 'root'];
        yield ['root.first\[name]', 'root'];
        yield ['root[first\.name]', 'root'];
        yield ['root[first\[name]', 'root'];
        yield ['root?.child[first\.name?]', 'root?.child'];
        yield ['root[first\.name].child\.name', 'root[first\.name]'];
        yield ['[root][first\.name]', '[root]'];
        yield ['root.first\.name?.child', 'root.first\.name?'];
        yield ['root[first\.name?][child]', 'root[first\.name?]'];
        yield ['[first\[name?].child', '[first\[name?]'];
    }

    public function testGetParentOfParentWithEscapedElements()
    {
        $propertyPath = new PropertyPath('root[first\.name].child\[name]');

        $this->assertEquals(new PropertyPath('root'), $propertyPath->getParent()->getParent());
    }

    public function testGetParentWhenThereIsNoParent()
    {
        $propertyPath = new PropertyPath('path');

        $this->assertNull($propertyPath->getParent());
    }

    public function testCopyConstructor()
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');
        $copy = new PropertyPath($propertyPath);

        $this->assertEquals($propertyPath, $copy);
    }

    public function testGetElement()
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->assertEquals('child', $propertyPath->getElement(2));
    }

    #[DataProvider('provideInvalidIndices')]
    public function testGetElementDoesNotAcceptInvalidIndices(int $index)
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->expectException(\OutOfBoundsException::class);

        $propertyPath->getElement($index);
    }

    public function testIsProperty()
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->assertTrue($propertyPath->isProperty(1));
        $this->assertFalse($propertyPath->isProperty(2));
    }

    #[DataProvider('provideInvalidIndices')]
    public function testIsPropertyDoesNotAcceptInvalidIndices(int $index)
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->expectException(\OutOfBoundsException::class);

        $propertyPath->isProperty($index);
    }

    public function testIsIndex()
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->assertFalse($propertyPath->isIndex(1));
        $this->assertTrue($propertyPath->isIndex(2));
    }

    #[DataProvider('provideInvalidIndices')]
    public function testIsIndexDoesNotAcceptInvalidIndices(int $index)
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->expectException(\OutOfBoundsException::class);

        $propertyPath->isIndex($index);
    }

    public function testIsNullSafe()
    {
        $propertyPath = new PropertyPath('customer?.orders[first?][id]');

        $this->assertTrue($propertyPath->isNullSafe(0));
        $this->assertFalse($propertyPath->isNullSafe(1));
        $this->assertTrue($propertyPath->isNullSafe(2));
        $this->assertFalse($propertyPath->isNullSafe(3));
    }

    #[DataProvider('provideInvalidIndices')]
    public function testIsNullSafeDoesNotAcceptInvalidIndices(int $index)
    {
        $propertyPath = new PropertyPath('grandpa.parent[child]');

        $this->expectException(\OutOfBoundsException::class);

        $propertyPath->isNullSafe($index);
    }

    public static function provideInvalidIndices(): iterable
    {
        yield 'negative index' => [-1];
        yield 'past the last element' => [3];
    }

    #[DataProvider('provideAppendPaths')]
    public function testAppend(string $basePath, string $subPath, string $expectedPath, string $message)
    {
        $this->assertSame($expectedPath, PropertyPath::append($basePath, $subPath), $message);
    }

    public static function provideAppendPaths(): iterable
    {
        return [
            ['foo', '', 'foo', 'It returns the basePath if subPath is empty'],
            ['', 'bar', 'bar', 'It returns the subPath if basePath is empty'],
            ['', '', '', 'It returns an empty string when both paths are empty'],
            ['foo', 'bar', 'foo.bar', 'It appends the subPath to the basePath'],
            ['foo', '[bar]', 'foo[bar]', 'It does not include the dot separator if subPath uses the array notation'],
            ['', '[bar]', '[bar]', 'It returns the bracketed subPath when basePath is empty'],
            ['foo[0]', '[1]', 'foo[0][1]', 'It chains bracketed segments without a dot separator'],
            ['foo[0]', 'bar', 'foo[0].bar', 'It joins a property after a bracketed segment with a dot'],
            ['foo', '\\[bar]', 'foo.\\[bar]', 'It treats an escaped opening bracket as a property and uses the dot separator'],
            ['0', 'bar', '0.bar', 'Leading zeros are kept.'],
            ['0', '1', '0.1', 'Leading zeros are kept on subPath too.'],
        ];
    }
}
