<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Attribute;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;

/**
 * Tests AttributeBag.
 *
 * @author Drak <drak@zikula.org>
 */
class AttributeBagTest extends TestCase
{
    private array $array = [];

    private ?AttributeBag $bag = null;

    protected function setUp(): void
    {
        $this->array = [
            'hello' => 'world',
            'always' => 'be happy',
            'user.login' => 'drak',
            'csrf.token' => [
                'a' => '1234',
                'b' => '4321',
            ],
            'category' => [
                'fishing' => [
                    'first' => 'cod',
                    'second' => 'sole',
                ],
            ],
        ];
        $this->bag = new AttributeBag('_sf');
        $this->bag->initialize($this->array);
    }

    protected function tearDown(): void
    {
        $this->bag = null;
        $this->array = [];
    }

    public function testInitialize()
    {
        $bag = new AttributeBag();
        $bag->initialize($this->array);
        $this->assertEquals($this->array, $bag->all());
        $array = ['should' => 'change'];
        $bag->initialize($array);
        $this->assertEquals($array, $bag->all());
    }

    public function testGetStorageKey()
    {
        $this->assertEquals('_sf', $this->bag->getStorageKey());
        $attributeBag = new AttributeBag('test');
        $this->assertEquals('test', $attributeBag->getStorageKey());
    }

    public function testGetSetName()
    {
        $this->assertEquals('attributes', $this->bag->getName());
        $this->bag->setName('foo');
        $this->assertEquals('foo', $this->bag->getName());
    }

    #[DataProvider('attributesProvider')]
    public function testHas($key, $value, $exists)
    {
        $this->assertEquals($exists, $this->bag->has($key));
    }

    #[DataProvider('attributesProvider')]
    public function testGet($key, $value, $expected)
    {
        $this->assertEquals($value, $this->bag->get($key));
    }

    public function testGetDefaults()
    {
        $this->assertNull($this->bag->get('user2.login'));
        $this->assertEquals('default', $this->bag->get('user2.login', 'default'));
    }

    public function testSet()
    {
        $this->bag->set('user.login', 'fabien');

        $this->assertSame('fabien', $this->bag->get('user.login'));
        $this->assertSame('fabien', $this->array['user.login']);
    }

    public function testNullAttribute()
    {
        $this->bag->set('new', null);

        $this->assertTrue($this->bag->has('new'));
        $this->assertNull($this->bag->get('new', 'default'));

        $this->bag->remove('new');

        $this->assertFalse($this->bag->has('new'));
        $this->assertSame('default', $this->bag->get('new', 'default'));
    }

    public function testAll()
    {
        $this->assertEquals($this->array, $this->bag->all());

        $this->bag->set('hello', 'fabien');
        $array = $this->array;
        $array['hello'] = 'fabien';
        $this->assertEquals($array, $this->bag->all());
    }

    public function testReplace()
    {
        $array = [];
        $array['name'] = 'jack';
        $array['foo.bar'] = 'beep';
        $this->bag->replace($array);
        $this->assertEquals($array, $this->bag->all());
        $this->assertNull($this->bag->get('hello'));
        $this->assertNull($this->bag->get('always'));
        $this->assertNull($this->bag->get('user.login'));
    }

    public function testRemove()
    {
        $this->assertSame('drak', $this->bag->remove('user.login'));
        $this->assertFalse($this->bag->has('user.login'));
        $this->assertNull($this->bag->remove('user.login'));
        $this->assertSame('world', $this->bag->get('hello'));
    }

    public function testClear()
    {
        $attributes = $this->array;

        $this->assertSame($attributes, $this->bag->clear());
        $this->assertSame([], $this->bag->all());
    }

    public static function attributesProvider()
    {
        return [
            ['hello', 'world', true],
            ['always', 'be happy', true],
            ['user.login', 'drak', true],
            ['csrf.token', ['a' => '1234', 'b' => '4321'], true],
            ['category', ['fishing' => ['first' => 'cod', 'second' => 'sole']], true],
            ['user2.login', null, false],
            ['never', null, false],
            ['bye', null, false],
            ['bye/for/now', null, false],
        ];
    }

    public function testGetIterator()
    {
        $i = 0;
        foreach ($this->bag as $key => $val) {
            $this->assertEquals($this->array[$key], $val);
            ++$i;
        }

        $this->assertSame(\count($this->array), $i);
    }

    public function testCount()
    {
        $this->assertCount(\count($this->array), $this->bag);
    }

    public function testNumericKeysAreExposedAsStrings()
    {
        $bag = new AttributeBag();
        $bag->set('123', 'foo');
        $bag->set('bar', 'baz');

        $keys = [];
        foreach ($bag as $key => $value) {
            $keys[] = $key;
        }

        $this->assertSame(['123', 'bar'], $keys);
    }

    public function testGetDoesNotIsolateValuesByDefault()
    {
        $object = new \stdClass();
        $array = ['obj' => $object];
        $bag = new AttributeBag();
        $bag->initialize($array);

        $this->assertSame($object, $bag->get('obj'));
    }

    public function testIsolatedGetReturnsTheSameCopyEveryTime()
    {
        $object = new \stdClass();
        $object->foo = 'bar';
        $array = ['obj' => $object, 'list' => [$object], 'scalars' => ['a' => 1], 'scalar' => 'value'];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);

        $copy = $bag->get('obj');
        $this->assertEquals($object, $copy);
        $this->assertNotSame($object, $copy);
        $this->assertSame($copy, $bag->get('obj'));

        $copy->foo = 'baz';
        $bag->get('list')[0]->foo = 'baz';

        $this->assertSame('bar', $array['obj']->foo);
        $this->assertSame('bar', $array['list'][0]->foo);
        $this->assertSame('baz', $bag->get('obj')->foo);
        $this->assertSame('baz', $bag->get('list')[0]->foo);
        $this->assertSame(['a' => 1], $bag->get('scalars'));
        $this->assertSame('value', $bag->get('scalar'));
    }

    public function testIsolatedSetSavesTheValueAsPassed()
    {
        $array = [];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);

        $object = new \stdClass();
        $object->foo = 'bar';
        $bag->set('obj', $object);
        $bag->set('list', [$object]);
        $object->foo = 'baz';

        $this->assertSame($object, $bag->get('obj'));
        $this->assertSame([$object], $bag->get('list'));
        $this->assertSame('bar', $array['obj']->foo);
        $this->assertSame('bar', $array['list'][0]->foo);

        $bag->set('obj', $object);

        $this->assertSame('baz', $array['obj']->foo);
        $this->assertNotSame($object, $array['obj']);
    }

    public function testIsolatedAllRemoveAndClearReturnTheIsolatedValues()
    {
        $object = new \stdClass();
        $array = ['obj' => $object, 'scalar' => 'value'];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);

        $copy = $bag->get('obj');
        $this->assertNotSame($object, $copy);
        $this->assertSame(['obj' => $copy, 'scalar' => 'value'], $bag->all());
        $this->assertSame(['obj' => $copy, 'scalar' => 'value'], iterator_to_array($bag));
        $this->assertSame($copy, $bag->remove('obj'));
        $this->assertSame(['scalar' => 'value'], $array);

        $bag->set('other', $object);
        $this->assertSame(['scalar' => 'value', 'other' => $object], $bag->clear());
        $this->assertSame([], $array);
        $this->assertSame([], $bag->clear());
    }

    public function testIsolatedAllCopiesValuesNotReadYet()
    {
        $object = new \stdClass();
        $array = ['obj' => $object];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);

        $all = $bag->all();
        $this->assertNotSame($object, $all['obj']);
        $this->assertSame($all['obj'], $bag->get('obj'));
    }

    public function testSettingAScalarReplacesTheIsolatedCopy()
    {
        $array = ['key' => new \stdClass()];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);
        $this->assertNotSame($array['key'], $bag->get('key'));

        $bag->set('key', 'replacement');

        $this->assertSame('replacement', $bag->get('key'));
        $this->assertSame('replacement', $array['key']);
    }

    public function testIsolatedReplaceDropsPreviousValues()
    {
        $array = [];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);

        $object = new \stdClass();
        $bag->set('obj', $object);
        $bag->replace(['other' => $object]);
        $this->assertNull($bag->get('obj'));
        $this->assertSame($object, $bag->get('other'));
        $this->assertNotSame($object, $array['other']);
        $this->assertSame(['other' => $object], $bag->clear());
    }

    public function testIsolatedInitializeDropsPreviousValues()
    {
        $object = new \stdClass();
        $array = ['obj' => $object];
        $bag = new AttributeBag('_sf2_attributes', true);
        $bag->initialize($array);
        $copy = $bag->get('obj');

        $newArray = ['obj' => $object];
        $bag->initialize($newArray);

        $newCopy = $bag->get('obj');
        $this->assertInstanceOf(\stdClass::class, $newCopy);
        $this->assertNotSame($copy, $newCopy);
        $this->assertNotSame($object, $newCopy);

        $bag->remove('obj');
        $this->assertSame([], $newArray);
        $this->assertSame(['obj' => $object], $array);
    }
}
