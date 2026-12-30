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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\PropertyAccess\Exception\InvalidArgumentException;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\PropertyAccess\Tests\Fixtures\AsymmetricVisibility;
use Symfony\Component\PropertyAccess\Tests\Fixtures\CustomPropertyPath;
use Symfony\Component\PropertyAccess\Tests\Fixtures\ExtendedUninitializedProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\ReadonlyPublicSet;
use Symfony\Component\PropertyAccess\Tests\Fixtures\ReturnTyped;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestAdderRemoverInvalidArgumentLength;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestAdderRemoverInvalidMethods;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClass;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassIsWritable;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassMagicCall;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassMagicGet;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassSetValue;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassStaticProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassStaticPropertyArrayObject;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassStaticPropertyWithAccessors;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassStaticPropertyWithMagicMethods;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassTypedProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestClassTypeErrorInsideCall;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestIgnoreVoidAccessor;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestPublicPropertyDynamicallyCreated;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestPublicPropertyGetterOnObject;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestPublicPropertyGetterOnObjectMagicGet;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TestSingularAndPluralProps;
use Symfony\Component\PropertyAccess\Tests\Fixtures\Ticket5775Object;
use Symfony\Component\PropertyAccess\Tests\Fixtures\TypeHinted;
use Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedObjectProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedPrivateProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedProperty;
use Symfony\Component\PropertyAccess\Tests\Fixtures\UnreferenceableArrays;
use Symfony\Component\PropertyAccess\Tests\Fixtures\UntypedVirtualProperty;
use Symfony\Component\PropertyInfo\PropertyReadInfo;
use Symfony\Component\PropertyInfo\PropertyReadInfoExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;
use Symfony\Component\PropertyInfo\PropertyWriteInfoExtractorInterface;

class PropertyAccessorTest extends TestCase
{
    private PropertyAccessorInterface $propertyAccessor;

    protected function setUp(): void
    {
        $this->propertyAccessor = new PropertyAccessor();
    }

    public function testPrefersPropertyOverMethodWithSameNameAndRequiredArgs()
    {
        $obj = new class {
            public bool $loaded = true;

            // Same name as property, but requires an argument: must NOT be called for reading
            public function loaded(string $arg): bool
            {
                throw new \RuntimeException('Method should not be invoked during property read');
            }
        };

        $this->assertTrue($this->propertyAccessor->getValue($obj, 'loaded'));
    }

    public static function getPathsWithMissingProperty()
    {
        return [
            [(object) ['firstName' => 'Bernhard'], 'lastName'],
            [(object) ['property' => (object) ['firstName' => 'Bernhard']], 'property.lastName'],
            [['index' => (object) ['firstName' => 'Bernhard']], '[index].lastName'],
            [new TestClass('Bernhard'), 'protectedProperty'],
            [new TestClass('Bernhard'), 'privateProperty'],
            [new TestClass('Bernhard'), 'protectedAccessor'],
            [new TestClass('Bernhard'), 'protectedIsAccessor'],
            [new TestClass('Bernhard'), 'protectedHasAccessor'],
            [new TestClass('Bernhard'), 'privateAccessor'],
            [new TestClass('Bernhard'), 'privateIsAccessor'],
            [new TestClass('Bernhard'), 'privateHasAccessor'],

            // Properties are not camelized
            [new TestClass('Bernhard'), 'public_property'],
        ];
    }

    public static function getPathsWithMissingIndex()
    {
        return [
            [['firstName' => 'Bernhard'], '[lastName]'],
            [[], '[index][lastName]'],
            [['index' => []], '[index][lastName]'],
            [['index' => ['firstName' => 'Bernhard']], '[index][lastName]'],
            [(object) ['property' => ['firstName' => 'Bernhard']], 'property[lastName]'],
        ];
    }

    #[DataProvider('getValidReadPropertyPaths')]
    public function testGetValue(array|object $objectOrArray, string $path, ?string $value)
    {
        $this->assertSame($value, $this->propertyAccessor->getValue($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingProperty')]
    public function testGetValueThrowsExceptionIfPropertyNotFound(array|object $objectOrArray, string $path)
    {
        $this->expectException(NoSuchPropertyException::class);
        $this->propertyAccessor->getValue($objectOrArray, $path);
    }

    #[DataProvider('getPathsWithMissingProperty')]
    public function testGetValueReturnsNullIfPropertyNotFoundAndExceptionIsDisabled(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_SET, PropertyAccessor::DO_NOT_THROW);

        $this->assertNull($this->propertyAccessor->getValue($objectOrArray, $path), $path);
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testGetValueThrowsNoExceptionIfIndexNotFound(array|object $objectOrArray, string $path)
    {
        $this->assertNull($this->propertyAccessor->getValue($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testGetValueThrowsExceptionIfIndexNotFoundAndIndexExceptionsEnabled(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);

        $this->expectException(NoSuchIndexException::class);

        $this->propertyAccessor->getValue($objectOrArray, $path);
    }

    public function testGetValueThrowsExceptionIfUninitializedProperty()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedProperty::$uninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue(new UninitializedProperty(), 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyWithGetter()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The method "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedPrivateProperty::getUninitialized()" returned "null", but expected type "array". Did you forget to initialize a property or to make the return type nullable using "?array"?');

        $this->propertyAccessor->getValue(new UninitializedPrivateProperty(), 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyWithGetterOfAnonymousClass()
    {
        $object = new class {
            private $uninitialized;

            public function getUninitialized(): array
            {
                return $this->uninitialized;
            }
        };

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The method "class@anonymous::getUninitialized()" returned "null", but expected type "array". Did you forget to initialize a property or to make the return type nullable using "?array"?');

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedNotNullablePropertyWithGetterOfAnonymousClass()
    {
        $object = new class {
            private string $uninitialized;

            public function getUninitialized(): string
            {
                return $this->uninitialized;
            }
        };

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "class@anonymous::$uninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyOfAnonymousClass()
    {
        $object = new class {
            public string $uninitialized;
        };

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "class@anonymous::$uninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyOfAnonymousClassIsReadByReference()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "class@anonymous::$uninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $object = new class {
            public string $uninitialized;

            public function __construct()
            {
                unset($this->uninitialized);
            }

            public function &__get($name)
            {
                return $this->$name;
            }
        };

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedNotNullableOfParentClass()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedProperty::$uninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue(new ExtendedUninitializedProperty(), 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedNotNullablePropertyWithGetterOfParentClass()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedProperty::$privateUninitialized" is not readable because it is typed "string". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue(new ExtendedUninitializedProperty(), 'privateUninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyWithGetterOfAnonymousStdClass()
    {
        $object = new class extends \stdClass {
            private $uninitialized;

            public function getUninitialized(): array
            {
                return $this->uninitialized;
            }
        };

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The method "stdClass@anonymous::getUninitialized()" returned "null", but expected type "array". Did you forget to initialize a property or to make the return type nullable using "?array"?');

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfUninitializedPropertyWithGetterOfAnonymousChildClass()
    {
        $object = new class extends UninitializedPrivateProperty {
        };

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The method "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedPrivateProperty@anonymous::getUninitialized()" returned "null", but expected type "array". Did you forget to initialize a property or to make the return type nullable using "?array"?');

        $this->propertyAccessor->getValue($object, 'uninitialized');
    }

    public function testGetValueThrowsExceptionIfNotArrayAccess()
    {
        $this->expectException(NoSuchIndexException::class);
        $this->propertyAccessor->getValue(new \stdClass(), '[index]');
    }

    public function testGetValueThrowsExceptionIfNestedValueIsNotArrayAccess()
    {
        $this->expectException(NoSuchIndexException::class);
        $this->propertyAccessor->getValue(['product' => new \stdClass()], '[product][name]');
    }

    public function testGetValueThrowsExceptionIfPropertyIsReadFromNestedArray()
    {
        $this->expectException(NoSuchPropertyException::class);
        $this->propertyAccessor->getValue(['product' => ['name' => 'Symfony']], '[product].name');
    }

    public function testGetValueThrowsExceptionIfIndexIsReadFromNestedString()
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->propertyAccessor->getValue(['product' => ['name' => 'Symfony']], '[product][name][0]');
    }

    public function testGetValueReadsMagicGet()
    {
        $this->assertSame('Bernhard', $this->propertyAccessor->getValue(new TestClassMagicGet('Bernhard'), 'magicProperty'));
    }

    public function testGetValueIgnoresMagicGet()
    {
        $this->expectException(NoSuchPropertyException::class);

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS);

        $propertyAccessor->getValue(new TestClassMagicGet('Bernhard'), 'magicProperty');
    }

    public function testGetValueReadsArrayWithMissingIndexForCustomPropertyPath()
    {
        $object = new \ArrayObject();
        $array = ['child' => ['index' => $object]];

        $this->assertNull($this->propertyAccessor->getValue($array, '[child][index][foo][bar]'));
        $this->assertSame([], $object->getArrayCopy());
    }

    // https://github.com/symfony/symfony/pull/4450
    public function testGetValueReadsMagicGetThatReturnsConstant()
    {
        $this->assertSame('constant value', $this->propertyAccessor->getValue(new TestClassMagicGet('Bernhard'), 'constantMagicProperty'));
    }

    public function testGetValueNotModifyObject()
    {
        $object = new \stdClass();
        $object->firstName = ['Bernhard'];

        $this->assertNull($this->propertyAccessor->getValue($object, 'firstName[1]'));
        $this->assertSame(['Bernhard'], $object->firstName);
    }

    public function testGetValueNotModifyObjectException()
    {
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);
        $object = new \stdClass();
        $object->firstName = ['Bernhard'];

        try {
            $propertyAccessor->getValue($object, 'firstName[1]');
        } catch (NoSuchIndexException $e) {
        }

        $this->assertSame(['Bernhard'], $object->firstName);
    }

    public function testGetValueDoesNotReadMagicCallByDefault()
    {
        $this->expectException(NoSuchPropertyException::class);
        $this->propertyAccessor->getValue(new TestClassMagicCall('Bernhard'), 'magicCallProperty');
    }

    public function testGetValueReadsMagicCallIfEnabled()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_SET | PropertyAccessor::MAGIC_CALL);

        $this->assertSame('Bernhard', $this->propertyAccessor->getValue(new TestClassMagicCall('Bernhard'), 'magicCallProperty'));
    }

    // https://github.com/symfony/symfony/pull/4450
    public function testGetValueReadsMagicCallThatReturnsConstant()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_CALL);

        $this->assertSame('constant value', $this->propertyAccessor->getValue(new TestClassMagicCall('Bernhard'), 'constantMagicCallProperty'));
    }

    #[DataProvider('getValidWritePropertyPaths')]
    public function testSetValue(array|object $objectOrArray, string $path, ?string $value)
    {
        $this->propertyAccessor->setValue($objectOrArray, $path, 'Updated');

        $this->assertSame('Updated', $this->propertyAccessor->getValue($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingProperty')]
    public function testSetValueThrowsExceptionIfPropertyNotFound(array|object $objectOrArray, string $path)
    {
        $this->expectException(NoSuchPropertyException::class);
        $this->propertyAccessor->setValue($objectOrArray, $path, 'Updated');
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testSetValueThrowsNoExceptionIfIndexNotFound(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor->setValue($objectOrArray, $path, 'Updated');

        $this->assertSame('Updated', $this->propertyAccessor->getValue($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testSetValueThrowsNoExceptionIfIndexNotFoundAndIndexExceptionsEnabled(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);
        $this->propertyAccessor->setValue($objectOrArray, $path, 'Updated');

        $this->assertSame('Updated', $this->propertyAccessor->getValue($objectOrArray, $path));
    }

    public function testSetValueThrowsExceptionIfNotArrayAccess()
    {
        $object = new \stdClass();

        $this->expectException(NoSuchIndexException::class);

        $this->propertyAccessor->setValue($object, '[index]', 'Updated');
    }

    public function testSetValueUpdatesMagicSet()
    {
        $author = new TestClassMagicGet('Bernhard');

        $this->propertyAccessor->setValue($author, 'magicProperty', 'Updated');

        $this->assertEquals('Updated', $author->__get('magicProperty'));
    }

    public function testSetValueIgnoresMagicSet()
    {
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS);

        $author = new TestClassMagicGet('Bernhard');

        $this->expectException(NoSuchPropertyException::class);

        $propertyAccessor->setValue($author, 'magicProperty', 'Updated');
    }

    public function testSetValueThrowsExceptionIfThereAreMissingParameters()
    {
        $object = new TestClass('Bernhard');

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->setValue($object, 'publicAccessorWithMoreRequiredParameters', 'Updated');
    }

    public function testSetValueDoesNotUpdateMagicCallByDefault()
    {
        $author = new TestClassMagicCall('Bernhard');

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->setValue($author, 'magicCallProperty', 'Updated');
    }

    public function testSetValueUpdatesMagicCallIfEnabled()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_CALL);

        $author = new TestClassMagicCall('Bernhard');

        $this->propertyAccessor->setValue($author, 'magicCallProperty', 'Updated');

        $this->assertEquals('Updated', $author->__call('getMagicCallProperty', []));
    }

    public function testGetValueWhenArrayValueIsNull()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);
        $this->assertNull($this->propertyAccessor->getValue(['index' => ['nullable' => null]], '[index][nullable]'));
    }

    public function testGetValueReadsUntypedNullPropertyOfArrayObjectSubclass()
    {
        $object = new class(['storage' => 'value']) extends \ArrayObject {
            public $untypedNull;
        };

        $this->assertTrue($this->propertyAccessor->isReadable($object, 'untypedNull'));
        $this->assertNull($this->propertyAccessor->getValue($object, 'untypedNull'));
    }

    #[DataProvider('getValidReadPropertyPaths')]
    public function testIsReadable(array|object $objectOrArray, string $path, ?string $value)
    {
        $this->assertTrue($this->propertyAccessor->isReadable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingProperty')]
    public function testIsReadableReturnsFalseIfPropertyNotFound(array|object $objectOrArray, string $path)
    {
        $this->assertFalse($this->propertyAccessor->isReadable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testIsReadableReturnsTrueIfIndexNotFound(array|object $objectOrArray, string $path)
    {
        // Non-existing indices can be read. In this case, null is returned
        $this->assertTrue($this->propertyAccessor->isReadable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testIsReadableReturnsFalseIfIndexNotFoundAndIndexExceptionsEnabled(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);

        // When exceptions are enabled, non-existing indices cannot be read
        $this->assertFalse($this->propertyAccessor->isReadable($objectOrArray, $path));
    }

    public function testIsReadableWithSinglePropertyPath()
    {
        $object = new class {
            public ?string $nullable = null;
            public string $uninitialized;
        };

        $this->assertTrue($this->propertyAccessor->isReadable($object, new PropertyPath('nullable')));
        $this->assertFalse($this->propertyAccessor->isReadable($object, new PropertyPath('uninitialized')));
        $this->assertTrue($this->propertyAccessor->isReadable($object, new PropertyPath('missing?')));
    }

    public function testIsReadableWithSingleIndexOnArrayAccess()
    {
        $this->assertTrue($this->propertyAccessor->isReadable(new \ArrayObject(['item' => 'value']), new PropertyPath('[item]')));
    }

    public function testIsReadableRecognizesMagicGet()
    {
        $this->assertTrue($this->propertyAccessor->isReadable(new TestClassMagicGet('Bernhard'), 'magicProperty'));
    }

    public function testIsReadableDoesNotRecognizeMagicCallByDefault()
    {
        $this->assertFalse($this->propertyAccessor->isReadable(new TestClassMagicCall('Bernhard'), 'magicCallProperty'));
    }

    public function testIsReadableRecognizesMagicCallIfEnabled()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_CALL);

        $this->assertTrue($this->propertyAccessor->isReadable(new TestClassMagicCall('Bernhard'), 'magicCallProperty'));
    }

    public function testIsReadableCachesPropertyPath()
    {
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);

        $this->assertTrue($propertyAccessor->isReadable(['foo' => ['bar' => 'baz']], '[foo][bar]'));

        $propertyPathCache = \Closure::bind(fn () => $this->propertyPathCache, $propertyAccessor, PropertyAccessor::class)();
        $this->assertEquals(['[foo][bar]' => new PropertyPath('[foo][bar]')], $propertyPathCache);
    }

    public function testIsReadableThrowsOnInvalidPropertyPath()
    {
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW, new ArrayAdapter());

        try {
            $propertyAccessor->isReadable(new \stdClass(), 'foo[bar');
            $this->fail('An InvalidPropertyPathException should have been thrown.');
        } catch (InvalidPropertyPathException) {
        }

        $this->expectException(InvalidPropertyPathException::class);

        $propertyAccessor->isReadable(new \stdClass(), 'foo[bar');
    }

    #[DataProvider('getValidWritePropertyPaths')]
    public function testIsWritable(array|object $objectOrArray, string $path, ?string $value)
    {
        $this->assertTrue($this->propertyAccessor->isWritable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingProperty')]
    public function testIsWritableReturnsFalseIfPropertyNotFound(array|object $objectOrArray, string $path)
    {
        $this->assertFalse($this->propertyAccessor->isWritable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testIsWritableReturnsTrueIfIndexNotFound(array|object $objectOrArray, string $path)
    {
        // Non-existing indices can be written. Arrays are created on-demand.
        $this->assertTrue($this->propertyAccessor->isWritable($objectOrArray, $path));
    }

    #[DataProvider('getPathsWithMissingIndex')]
    public function testIsWritableReturnsTrueIfIndexNotFoundAndIndexExceptionsEnabled(array|object $objectOrArray, string $path)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);

        // Non-existing indices can be written even if exceptions are enabled
        $this->assertTrue($this->propertyAccessor->isWritable($objectOrArray, $path));
    }

    public function testIsWritableRecognizesMagicSet()
    {
        $this->assertTrue($this->propertyAccessor->isWritable(new TestClassMagicGet('Bernhard'), 'magicProperty'));
    }

    public function testIsWritableDoesNotRecognizeMagicCallByDefault()
    {
        $this->assertFalse($this->propertyAccessor->isWritable(new TestClassMagicCall('Bernhard'), 'magicCallProperty'));
    }

    public function testIsWritableRecognizesMagicCallIfEnabled()
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_CALL);

        $this->assertTrue($this->propertyAccessor->isWritable(new TestClassMagicCall('Bernhard'), 'magicCallProperty'));
    }

    public static function getValidWritePropertyPaths()
    {
        return [
            [['Bernhard', 'Schussek'], '[0]', 'Bernhard'],
            [['Bernhard', 'Schussek'], '[1]', 'Schussek'],
            [['firstName' => 'Bernhard'], '[firstName]', 'Bernhard'],
            [['index' => ['firstName' => 'Bernhard']], '[index][firstName]', 'Bernhard'],
            [(object) ['firstName' => 'Bernhard'], 'firstName', 'Bernhard'],
            [(object) ['first.Name' => 'Bernhard'], 'first.Name', 'Bernhard'],
            [(object) ['property' => ['firstName' => 'Bernhard']], 'property[firstName]', 'Bernhard'],
            [['index' => (object) ['firstName' => 'Bernhard']], '[index].firstName', 'Bernhard'],
            [(object) ['property' => (object) ['firstName' => 'Bernhard']], 'property.firstName', 'Bernhard'],

            // Accessor methods
            [new TestClass('Bernhard'), 'publicProperty', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicAccessor', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicAccessorWithDefaultValue', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicAccessorWithRequiredAndDefaultValue', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicIsAccessor', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicHasAccessor', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicGetSetter', 'Bernhard'],
            [new TestClass('Bernhard'), 'publicCanAccessor', 'Bernhard'],

            // Methods are camelized
            [new TestClass('Bernhard'), 'public_accessor', 'Bernhard'],
            [new TestClass('Bernhard'), '_public_accessor', 'Bernhard'],

            // Missing indices
            [['index' => []], '[index][firstName]', null],
            [['root' => ['index' => []]], '[root][index][firstName]', null],

            // Special chars
            [['%!@$§.' => 'Bernhard'], '[%!@$§.]', 'Bernhard'],
            [['index' => ['%!@$§.' => 'Bernhard']], '[index][%!@$§.]', 'Bernhard'],
            [(object) ['%!@$§' => 'Bernhard'], '%!@$§', 'Bernhard'],
            [(object) ['property' => (object) ['%!@$§' => 'Bernhard']], 'property.%!@$§', 'Bernhard'],

            // nested objects and arrays
            [['foo' => new TestClass('bar')], '[foo].publicGetSetter', 'bar'],
            [new TestClass(['foo' => 'bar']), 'publicGetSetter[foo]', 'bar'],
            [new TestClass(new TestClass('bar')), 'publicGetter.publicGetSetter', 'bar'],
            [new TestClass(['foo' => new TestClass('bar')]), 'publicGetter[foo].publicGetSetter', 'bar'],
            [new TestClass(new TestClass(new TestClass('bar'))), 'publicGetter.publicGetter.publicGetSetter', 'bar'],
            [new TestClass(['foo' => ['baz' => new TestClass('bar')]]), 'publicGetter[foo][baz].publicGetSetter', 'bar'],
        ];
    }

    public static function getValidReadPropertyPaths(): iterable
    {
        yield from self::getValidWritePropertyPaths();

        // Optional paths can only be read and can't be written to.
        yield [(object) [], 'foo?', null];
        yield [(object) ['foo' => (object) ['firstName' => 'Bernhard']], 'foo.bar?', null];
        yield [(object) ['foo' => (object) ['firstName' => 'Bernhard']], 'foo.bar?.baz?', null];
        yield [(object) ['foo' => null], 'foo?.bar', null];
        yield [(object) ['foo' => null], 'foo?.bar.baz', null];
        yield [(object) ['foo' => (object) ['bar' => null]], 'foo?.bar?.baz', null];
        yield [(object) ['foo' => (object) ['bar' => null]], 'foo.bar?.baz', null];

        yield from self::getNullSafeIndexPaths();
    }

    #[TestWith([[]])]
    #[TestWith([new \ArrayObject()])]
    public function testWritingCreatesTheArrayOfAMissingNullSafeIndex(array|\ArrayObject $objectOrArray)
    {
        $this->assertTrue($this->propertyAccessor->isWritable($objectOrArray, '[foo?][bar]'));

        $this->propertyAccessor->setValue($objectOrArray, '[foo?][bar]', 'baz');

        $this->assertSame(['bar' => 'baz'], $objectOrArray['foo']);
    }

    public static function getNullSafeIndexPaths(): iterable
    {
        yield [(object) ['foo' => ['bar' => null]], 'foo[bar?].baz', null];
        yield [(object) ['foo' => []], 'foo[bar?].baz', null];
        yield [[], '[foo?]', null];
        yield [[], '[foo?].bar', null];
        yield [[], '[foo?][bar]', null];
        yield [new \ArrayObject(), '[foo?].bar', null];
        yield [new \ArrayObject(), '[foo?][bar]', null];
        yield [['foo' => ['firstName' => 'Bernhard']], '[foo][bar?]', null];
        yield [['foo' => ['firstName' => 'Bernhard']], '[foo][bar?][baz?]', null];
    }

    #[DataProvider('getNullSafeIndexPaths')]
    public function testNullSafeIndexWithThrowOnInvalidIndex(array|object $objectOrArray, string $path, ?string $value)
    {
        $this->propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_INDEX | PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH);

        $this->assertSame($value, $this->propertyAccessor->getValue($objectOrArray, $path));
    }

    public function testTicket5755()
    {
        $object = new Ticket5775Object();

        $this->propertyAccessor->setValue($object, 'property', 'foobar');

        $this->assertEquals('foobar', $object->getProperty());
    }

    public function testSetValueDeepWithMagicGetter()
    {
        $obj = new TestClassMagicGet('foo');
        $obj->publicProperty = ['foo' => ['bar' => 'some_value']];
        $this->propertyAccessor->setValue($obj, 'publicProperty[foo][bar]', 'Updated');
        $this->assertSame('Updated', $obj->publicProperty['foo']['bar']);
    }

    public static function getReferenceChainObjectsForSetValue()
    {
        return [
            [['a' => ['b' => ['c' => 'old-value']]], '[a][b][c]', 'new-value'],
            [new TestClassSetValue(new TestClassSetValue('old-value')), 'value.value', 'new-value'],
            [new TestClassSetValue(['a' => ['b' => ['c' => new TestClassSetValue('old-value')]]]), 'value[a][b][c].value', 'new-value'],
            [new TestClassSetValue(['a' => ['b' => 'old-value']]), 'value[a][b]', 'new-value'],
            [new \ArrayIterator(['a' => ['b' => ['c' => 'old-value']]]), '[a][b][c]', 'new-value'],
        ];
    }

    #[DataProvider('getReferenceChainObjectsForSetValue')]
    public function testSetValueForReferenceChainIssue($object, $path, $value)
    {
        $this->propertyAccessor->setValue($object, $path, $value);

        $this->assertEquals($value, $this->propertyAccessor->getValue($object, $path));
    }

    public static function getReferenceChainObjectsForIsWritable()
    {
        return [
            [new TestClassIsWritable(['a' => ['b' => 'old-value']]), 'value[a][b]', false],
            [new TestClassIsWritable(new \ArrayIterator(['a' => ['b' => 'old-value']])), 'value[a][b]', true],
            [new TestClassIsWritable(['a' => ['b' => ['c' => new TestClassSetValue('old-value')]]]), 'value[a][b][c].value', true],
        ];
    }

    #[DataProvider('getReferenceChainObjectsForIsWritable')]
    public function testIsWritableForReferenceChainIssue($object, $path, $value)
    {
        $this->assertEquals($value, $this->propertyAccessor->isWritable($object, $path));
    }

    public function testThrowTypeError()
    {
        $object = new TypeHinted();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "DateTimeImmutable", "string" given at property path "date"');

        $this->propertyAccessor->setValue($object, 'date', 'This is a string, \DateTimeImmutable expected.');
    }

    public function testThrowTypeErrorWithNullArgument()
    {
        $object = new TypeHinted();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "DateTimeImmutable", "null" given');

        $this->propertyAccessor->setValue($object, 'date', null);
    }

    public function testSetTypeHint()
    {
        $date = new \DateTimeImmutable();
        $object = new TypeHinted();

        $this->propertyAccessor->setValue($object, 'date', $date);
        $this->assertSame($date, $object->getDate());
    }

    public function testArrayNotBeeingOverwritten()
    {
        $value = ['value1' => 'foo', 'value2' => 'bar'];
        $object = new TestClass($value);

        $this->propertyAccessor->setValue($object, 'publicAccessor[value2]', 'baz');
        $this->assertSame('baz', $this->propertyAccessor->getValue($object, 'publicAccessor[value2]'));
        $this->assertSame(['value1' => 'foo', 'value2' => 'baz'], $object->getPublicAccessor());
    }

    public function testSetValueUpdatesArrayPropertiesInPlace()
    {
        $object = new class {
            public array $items = ['a' => 1];
            public int $setterCalls = 0;

            public function setItems(array $items): void
            {
                ++$this->setterCalls;
                $this->items = $items;
            }
        };

        $this->propertyAccessor->setValue($object, 'items[b]', 2);

        $this->assertSame(['a' => 1, 'b' => 2], $object->items);
        $this->assertSame(0, $object->setterCalls);
    }

    public function testCacheReadAccess()
    {
        $obj = new TestClass('foo');

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, new ArrayAdapter());
        $this->assertEquals('foo', $propertyAccessor->getValue($obj, 'publicGetSetter'));
        $propertyAccessor->setValue($obj, 'publicGetSetter', 'bar');
        $propertyAccessor->setValue($obj, 'publicGetSetter', 'baz');
        $this->assertEquals('baz', $propertyAccessor->getValue($obj, 'publicGetSetter'));
    }

    public function testNullReadInfoIsCached()
    {
        $obj = new \stdClass();
        $obj->foo = 'bar';

        $extractor = $this->createMock(PropertyReadInfoExtractorInterface::class);
        $extractor->expects($this->once())
            ->method('getReadInfo')
            ->with(\stdClass::class, 'foo')
            ->willReturn(null);

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, null, $extractor);

        $this->assertSame('bar', $propertyAccessor->getValue($obj, 'foo'));
        $this->assertSame('bar', $propertyAccessor->getValue($obj, 'foo'));
    }

    public function testReadInfoIsCachedPerClass()
    {
        $getter = new class {
            public function getFoo()
            {
                return 'getter';
            }
        };
        $property = new class {
            public $foo = 'property';
        };

        $cache = new ArrayAdapter();
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, $cache);

        $this->assertSame('getter', $propertyAccessor->getValue($getter, 'foo'));
        $this->assertSame('property', $propertyAccessor->getValue($property, 'foo'));
        $this->assertSame('getter', $propertyAccessor->getValue($getter, 'foo'));

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, $cache);

        $this->assertSame('property', $propertyAccessor->getValue($property, 'foo'));
        $this->assertSame('getter', $propertyAccessor->getValue($getter, 'foo'));
    }

    public function testNullSafePathOnScalarIsNotReadable()
    {
        $object = (object) ['property' => 'Bernhard'];

        $this->assertFalse($this->propertyAccessor->isReadable($object, 'property?.lastName'));

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->getValue($object, 'property?.lastName');
    }

    public function testCachePoolIgnoresUndeclaredNames()
    {
        $object = new class {
            public $name;
            public $values = [];
            private $fullName;

            public function getFullName()
            {
                return $this->fullName;
            }

            public function setFullName($fullName)
            {
                $this->fullName = $fullName;
            }

            public function __get($name)
            {
                return $this->values[$name] ?? null;
            }

            public function __set($name, $value): void
            {
                $this->values[$name] = $value;
            }
        };
        $cache = new ArrayAdapter();
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_SET, PropertyAccessor::DO_NOT_THROW, $cache);

        foreach (['name', 'fullName', 'full_name', 'FullName'] as $property) {
            $propertyAccessor->setValue($object, $property, $property);
            $this->assertSame($property, $propertyAccessor->getValue($object, $property));
        }

        $cachedKeys = array_keys(array_filter($cache->getValues()));
        $this->assertCount(8, $cachedKeys);

        foreach (['FULLNAME', 'fullname', 'full__name', '_full_name', 'full_name_', 'full name'] as $property) {
            $propertyAccessor->setValue($object, $property, $property);
            $this->assertSame($property, $propertyAccessor->getValue($object, $property));
        }

        $propertyAccessor->setValue($object, 'magic', 'value');
        $this->assertSame('value', $propertyAccessor->getValue($object, 'magic'));
        $this->assertSame(['magic' => 'value'], $object->values);
        $this->assertNull($propertyAccessor->getValue(new \stdClass(), 'unknown'));
        $this->assertSame('value', $propertyAccessor->getValue(['key' => 'value'], '[key]'));

        $this->assertSame($cachedKeys, array_keys(array_filter($cache->getValues())));
    }

    public function testCacheSizeLimit()
    {
        $object = new TestClassMagicGet('foo');
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_SET, PropertyAccessor::DO_NOT_THROW);

        for ($i = 0; $i < 2000; ++$i) {
            $propertyAccessor->setValue($object, 'property'.$i, $i);
            $propertyAccessor->getValue($object, 'property'.$i);
            $propertyAccessor->getValue([], '[property'.$i.']');
        }

        $caches = \Closure::bind(fn () => [$this->propertyPathCache, $this->readPropertyCache[TestClassMagicGet::class], $this->writePropertyCache], $propertyAccessor, PropertyAccessor::class)();

        foreach ($caches as $cache) {
            $this->assertLessThanOrEqual(1001, \count($cache));
        }
    }

    public function testAttributeWithSpecialChars()
    {
        $obj = new \stdClass();
        $obj->{'@foo'} = 'bar';
        $obj->{'a/b'} = '1';
        $obj->{'a%2Fb'} = '2';

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, new ArrayAdapter());
        $this->assertSame('bar', $propertyAccessor->getValue($obj, '@foo'));
        $this->assertSame('1', $propertyAccessor->getValue($obj, 'a/b'));
        $this->assertSame('2', $propertyAccessor->getValue($obj, 'a%2Fb'));
    }

    public function testThrowTypeErrorWithInterface()
    {
        $object = new TypeHinted();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "Countable", "string" given');

        $this->propertyAccessor->setValue($object, 'countable', 'This is a string, \Countable expected.');
    }

    public function testThrowTypeErrorOnSetterOfAnonymousClass()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "int", "string" given at property path "foo".');
        $object = new class {
            public function setFoo(int $foo): void
            {
            }
        };

        $this->propertyAccessor->setValue($object, 'foo', 'bar');
    }

    public function testThrowTypeErrorOnPropertyOfAnonymousClassWithSpacesInItsName()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "int", "string" given at property path "foo".');
        // the name of anonymous classes declared in eval()'d code contains spaces
        $object = eval('return new class { public int $foo = 0; };');

        $this->propertyAccessor->setValue($object, 'foo', 'bar');
    }

    public function testThrowTypeErrorOnSetterOfAnonymousClassWithSpacesInItsName()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "int", "string" given at property path "foo".');
        // the name of anonymous classes declared in eval()'d code contains spaces
        $object = eval('return new class { public function setFoo(int $foo): void {} };');

        $this->propertyAccessor->setValue($object, 'foo', 'bar');
    }

    public function testAnonymousClassRead()
    {
        $value = 'bar';

        $obj = $this->generateAnonymousClass($value);

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, new ArrayAdapter());

        $this->assertEquals($value, $propertyAccessor->getValue($obj, 'foo'));
    }

    public function testAnonymousClassReadThrowExceptionOnInvalidPropertyPath()
    {
        $obj = $this->generateAnonymousClass('bar');

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->getValue($obj, 'invalid_property');
    }

    public function testAnonymousClassReadReturnsNullOnInvalidPropertyWithDisabledException()
    {
        $obj = $this->generateAnonymousClass('bar');

        $this->propertyAccessor = PropertyAccess::createPropertyAccessorBuilder()->disableExceptionOnInvalidPropertyPath()->getPropertyAccessor();

        $this->assertNull($this->propertyAccessor->getValue($obj, 'invalid_property'));
    }

    public function testAnonymousClassWrite()
    {
        $value = 'bar';

        $obj = $this->generateAnonymousClass('');

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, new ArrayAdapter());
        $propertyAccessor->setValue($obj, 'foo', $value);

        $this->assertEquals($value, $propertyAccessor->getValue($obj, 'foo'));
    }

    private function generateAnonymousClass($value)
    {
        return new class($value) {
            private $foo;

            public function __construct($foo)
            {
                $this->foo = $foo;
            }

            public function getFoo()
            {
                return $this->foo;
            }

            public function setFoo($foo)
            {
                $this->foo = $foo;
            }
        };
    }

    public function testThrowTypeErrorInsideSetterCall()
    {
        $object = new TestClassTypeErrorInsideCall();

        $this->expectException(\TypeError::class);

        $this->propertyAccessor->setValue($object, 'property', 'foo');
    }

    public function testDoNotDiscardReturnTypeError()
    {
        $object = new ReturnTyped();

        $this->expectException(\TypeError::class);

        $this->propertyAccessor->setValue($object, 'foos', [new \DateTimeImmutable()]);
    }

    public function testDoNotDiscardReturnTypeErrorWhenWriterMethodIsMisconfigured()
    {
        $object = new ReturnTyped();

        $this->expectException(\TypeError::class);

        $this->propertyAccessor->setValue($object, 'name', 'foo');
    }

    public function testWriteToSingularPropertyWhilePluralOneExists()
    {
        $object = new TestSingularAndPluralProps();

        $this->propertyAccessor->isWritable($object, 'email'); // cache access info
        $this->propertyAccessor->setValue($object, 'email', 'test@email.com');

        self::assertEquals('test@email.com', $object->getEmail());
        self::assertSame([], $object->getEmails());
    }

    public function testWriteToPluralPropertyWhileSingularOneExists()
    {
        $object = new TestSingularAndPluralProps();

        $this->propertyAccessor->isWritable($object, 'emails'); // cache access info
        $this->propertyAccessor->setValue($object, 'emails', ['test@email.com']);

        $this->assertEquals(['test@email.com'], $object->getEmails());
        $this->assertNull($object->getEmail());
    }

    public function testAdderAndRemoverArePreferredOverSetter()
    {
        $object = new TestPluralAdderRemoverAndSetter();

        $this->propertyAccessor->isWritable($object, 'emails'); // cache access info
        $this->propertyAccessor->setValue($object, 'emails', ['test@email.com']);

        $this->assertEquals(['test@email.com'], $object->getEmails());
    }

    public function testAdderAndRemoverArePreferredOverSetterForSameSingularAndPlural()
    {
        $object = new TestPluralAdderRemoverAndSetterSameSingularAndPlural();

        $this->propertyAccessor->isWritable($object, 'aircraft'); // cache access info
        $this->propertyAccessor->setValue($object, 'aircraft', ['aeroplane']);

        $this->assertEquals(['aeroplane'], $object->getAircraft());
    }

    public function testCollectionWritePreservesStrictMembership()
    {
        $item = (object) ['id' => 1];
        $object = new class($item) {
            public array $items;
            public array $calls = [];

            public function __construct(object $item)
            {
                $this->items = [$item];
            }

            public function addItem(mixed $item): void
            {
                $this->calls[] = 'add';
                $this->items[] = $item;
            }

            public function removeItem(mixed $item): void
            {
                $this->calls[] = 'remove';
                array_shift($this->items);
            }
        };

        $this->propertyAccessor->setValue($object, 'items', [$item]);
        $this->assertSame([], $object->calls);

        $replacement = clone $item;
        $this->propertyAccessor->setValue($object, 'items', [$replacement]);
        $this->assertSame(['remove', 'add'], $object->calls);
        $this->assertSame([$replacement], $object->items);

        $object->items = [\NAN];
        $object->calls = [];
        $this->propertyAccessor->setValue($object, 'items', $object->items);
        $this->assertSame(['remove', 'add'], $object->calls);
    }

    public function testLargeObjectCollectionWriteDiffsByIdentity()
    {
        $createObject = static fn (array $items) => new class($items) {
            public array $calls = [];

            public function __construct(public array $items)
            {
            }

            public function addItem(object $item): void
            {
                $this->calls[] = 'add '.$item->id;
                $this->items[] = $item;
            }

            public function removeItem(object $item): void
            {
                $this->calls[] = 'remove '.$item->id;
                foreach ($this->items as $key => $value) {
                    if ($value === $item) {
                        array_splice($this->items, $key, 1);

                        return;
                    }
                }
            }
        };
        $items = [];
        for ($i = 0; $i < 30; ++$i) {
            $items[] = (object) ['id' => $i];
        }

        $object = $createObject(\array_slice($items, 0, 20));
        $this->propertyAccessor->setValue($object, 'items', array_reverse(\array_slice($items, 0, 20)));
        $this->assertSame([], $object->calls);
        $this->assertSame(\array_slice($items, 0, 20), $object->items);

        $object = $createObject(\array_slice($items, 0, 20));
        $this->propertyAccessor->setValue($object, 'items', array_merge(\array_slice($items, 0, 10), \array_slice($items, 20)));
        $expectedCalls = [];
        for ($i = 10; $i < 20; ++$i) {
            $expectedCalls[] = 'remove '.$i;
        }
        for ($i = 20; $i < 30; ++$i) {
            $expectedCalls[] = 'add '.$i;
        }
        $this->assertSame($expectedCalls, $object->calls);
        $this->assertSame(array_merge(\array_slice($items, 0, 10), \array_slice($items, 20)), $object->items);

        $object = $createObject(\array_slice($items, 0, 20));
        $duplicate = (object) ['id' => 100];
        $this->propertyAccessor->setValue($object, 'items', [...\array_slice($items, 0, 18), $duplicate, $duplicate]);
        $this->assertSame(['remove 18', 'remove 19', 'add 100', 'add 100'], $object->calls);
        $this->assertSame([...\array_slice($items, 0, 18), $duplicate, $duplicate], $object->items);

        $object = $createObject([$items[0], ...\array_slice($items, 0, 20)]);
        $this->propertyAccessor->setValue($object, 'items', \array_slice($items, 1, 20));
        $this->assertSame(['remove 0', 'remove 0', 'add 20'], $object->calls);
        $this->assertSame(\array_slice($items, 1, 20), $object->items);

        $object = $createObject([...\array_slice($items, 0, 20), 'not an object']);
        $this->propertyAccessor->setValue($object, 'items', [...\array_slice($items, 1, 20), 'not an object']);
        $this->assertSame(['remove 0', 'add 20'], $object->calls);
    }

    public function testAdderWithoutRemover()
    {
        $object = new TestAdderRemoverInvalidMethods();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The add method "addFoo" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestAdderRemoverInvalidMethods" was found, but the corresponding remove method "removeFoo" was not found\./');

        $this->propertyAccessor->setValue($object, 'foos', [1, 2]);
    }

    public function testRemoverWithoutAdder()
    {
        $object = new TestAdderRemoverInvalidMethods();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The remove method "removeBar" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestAdderRemoverInvalidMethods" was found, but the corresponding add method "addBar" was not found\./');

        $this->propertyAccessor->setValue($object, 'bars', [1, 2]);
    }

    public function testAdderWithoutRemoverIsReportedWhenTheValueIsNotACollection()
    {
        $object = new TestAdderRemoverInvalidMethods();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The add method "addFoo" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestAdderRemoverInvalidMethods" was found, but the corresponding remove method "removeFoo" was not found\./');

        $this->propertyAccessor->setValue($object, 'foos', 'not a collection');
    }

    public function testAdderAndRemoveNeedsTheExactParametersDefined()
    {
        $object = new TestAdderRemoverInvalidArgumentLength();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The method "addFoo" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestAdderRemoverInvalidArgumentLength" requires 0 arguments, but should accept only 1\./');

        $this->propertyAccessor->setValue($object, 'foo', [1, 2]);
    }

    public function testSetterNeedsTheExactParametersDefined()
    {
        $object = new TestAdderRemoverInvalidArgumentLength();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The method "setBar" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestAdderRemoverInvalidArgumentLength" requires 2 arguments, but should accept only 1\./');

        $this->propertyAccessor->setValue($object, 'bar', [1, 2]);
    }

    public function testErrorsAreJoinedWithSinglePeriods()
    {
        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('The method "addFoo" in class "Symfony\Component\PropertyAccess\Tests\Fixtures\TestAdderRemoverInvalidArgumentLength" requires 0 arguments, but should accept only 1. The method "removeFoo" in class "Symfony\Component\PropertyAccess\Tests\Fixtures\TestAdderRemoverInvalidArgumentLength" requires 2 arguments, but should accept only 1.');
        $object = new TestAdderRemoverInvalidArgumentLength();
        $this->propertyAccessor->setValue($object, 'foo', [1, 2]);
    }

    public function testSetterNeedsPublicAccess()
    {
        $object = new TestClassSetValue(0);

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*The method "setFoo" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestClassSetValue" was found but does not have public access./');

        $this->propertyAccessor->setValue($object, 'foo', 1);
    }

    public function testGetPublicProperty()
    {
        $value = 'A';
        $path = 'a';
        $object = new TestPublicPropertyGetterOnObject();

        $this->assertSame($value, $this->propertyAccessor->getValue($object, $path));
    }

    public function testGetPrivateProperty()
    {
        $object = new TestPublicPropertyGetterOnObject();

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessageMatches('/.*Can\'t get a way to read the property "b" in class "Symfony\\\Component\\\PropertyAccess\\\Tests\\\Fixtures\\\TestPublicPropertyGetterOnObject./');
        $this->propertyAccessor->getValue($object, 'b');
    }

    public function testGetDynamicPublicProperty()
    {
        $value = 'Bar';
        $path = 'foo';
        $object = new TestPublicPropertyDynamicallyCreated('Bar');

        $this->assertSame($value, $this->propertyAccessor->getValue($object, $path));
    }

    public function testGetDynamicPublicPropertyWithMagicGetterDisallow()
    {
        $object = new TestPublicPropertyGetterOnObjectMagicGet();
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS);

        $this->expectException(NoSuchPropertyException::class);
        $propertyAccessor->getValue($object, 'c');
    }

    public function testGetDynamicPublicPropertyWithMagicGetterAllow()
    {
        $value = 'B';
        $path = 'b';
        $object = new TestPublicPropertyGetterOnObjectMagicGet();
        $this->assertSame($value, $this->propertyAccessor->getValue($object, $path));
    }

    public function testSetSimpleXmlElementChild()
    {
        $xml = new \SimpleXMLElement('<root><message></message></root>');

        $this->assertTrue($this->propertyAccessor->isWritable($xml, 'message'));
        $this->assertFalse($this->propertyAccessor->isWritable($xml, 'missing'));

        $this->propertyAccessor->setValue($xml, 'message', 123);

        $this->assertSame('123', (string) $xml->message);

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "missing" in class "SimpleXMLElement".');

        $this->propertyAccessor->setValue($xml, 'missing', 123);
    }

    public function testSetChildOfSimpleXmlElementSubclass()
    {
        $xml = new class('<root><message>Hello</message></root>') extends \SimpleXMLElement {
        };

        $this->assertTrue($this->propertyAccessor->isWritable($xml, 'message'));

        $this->propertyAccessor->setValue($xml, 'message', 123);

        $this->assertSame('123', (string) $xml->message);
    }

    public function testSetSimpleXmlElementAttribute()
    {
        $xml = new \SimpleXMLElement('<root message="Hello"/>');
        $attributes = $xml->attributes();

        $this->assertTrue($this->propertyAccessor->isWritable($attributes, 'message'));

        $this->propertyAccessor->setValue($attributes, 'message', 123);

        $this->assertSame('123', (string) $xml['message']);
    }

    public function testSimpleXmlElementChildrenWithSameNameAreNotWritable()
    {
        $xml = new \SimpleXMLElement('<root><message>a</message><message>b</message></root>');

        $this->assertFalse($this->propertyAccessor->isWritable($xml, 'message'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "message" in class "SimpleXMLElement".');

        $this->propertyAccessor->setValue($xml, 'message', 'c');
    }

    public function testSetDynamicPropertyOfClassWithAllowDynamicProperties()
    {
        $object = new TestPublicPropertyDynamicallyCreated('Bar');

        $this->assertTrue($this->propertyAccessor->isWritable($object, 'foo'));

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');

        $this->assertSame('Baz', $object->foo);
    }

    public function testSetDynamicPropertyOfChildOfClassWithAllowDynamicProperties()
    {
        $object = new class('Bar') extends TestPublicPropertyDynamicallyCreated {
        };

        $this->assertTrue($this->propertyAccessor->isWritable($object, 'foo'));

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');

        $this->assertSame('Baz', $object->foo);
    }

    public function testPrivatePropertyOfClassWithAllowDynamicPropertiesIsNotWritable()
    {
        $object = new #[\AllowDynamicProperties] class {
            private $foo = 'Bar';
        };

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'foo'));

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDynamicPropertyOfClassWithoutAllowDynamicPropertiesIsNotWritable()
    {
        $object = new class {
        };
        $object->foo = 'Bar';

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'foo'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "foo"');

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDynamicPropertyOfChildOfInternalClassIsNotWritable()
    {
        $object = new class extends \Exception {
        };
        $object->foo = 'Bar';

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'foo'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "foo"');

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testPdoRowColumnIsNotWritable()
    {
        $row = (new \PDO('sqlite::memory:'))->query('SELECT 1 AS foo')->fetch(\PDO::FETCH_LAZY);

        $this->assertFalse($this->propertyAccessor->isWritable($row, 'foo'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "foo" in class "PDORow".');

        $this->propertyAccessor->setValue($row, 'foo', 'Baz');
    }

    public function testPropertyOfIncompleteClassIsNotWritable()
    {
        $object = unserialize('O:16:"NotExistingClass":1:{s:3:"foo";s:3:"Bar";}');

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'foo'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage('Could not determine access type for property "foo" in class "__PHP_Incomplete_Class".');

        $this->propertyAccessor->setValue($object, 'foo', 'Baz');
    }

    public function testSetValueCallsMagicSetForNonPublicPropertyOfStdClassSubclass()
    {
        $object = new class extends \stdClass {
            public array $calls = [];
            protected $foo;

            public function __set(string $name, mixed $value): void
            {
                $this->calls[] = [$name, $value];
            }
        };
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS);

        $this->assertTrue($propertyAccessor->isWritable($object, 'foo'));

        $propertyAccessor->setValue($object, 'foo', 'Baz');

        $this->assertSame([['foo', 'Baz']], $object->calls);
    }

    public function testSetValueWrongTypeShouldThrowWrappedException()
    {
        $object = new TestClassTypedProperty();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected argument of type "float", "string" given at property path "publicProperty"');
        $this->propertyAccessor->setValue($object, 'publicProperty', 'string');
    }

    public function testCastDateTime()
    {
        $object = new TypeHinted();

        $this->propertyAccessor->setValue($object, 'date', new \DateTime());

        $this->assertInstanceOf(\DateTimeImmutable::class, $object->getDate());
    }

    public function testCastDateTimeImmutable()
    {
        $object = new TypeHinted();

        $this->propertyAccessor->setValue($object, 'date_mutable', new \DateTimeImmutable());

        $this->assertInstanceOf(\DateTime::class, $object->getDate());
    }

    public function testGetValuePropertyThrowsExceptionIfUninitializedWithoutLazyGhost()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedObjectProperty::$uninitialized" is not readable because it is typed "DateTimeInterface". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue(new UninitializedObjectProperty(), 'uninitialized');
    }

    public function testGetValueGetterThrowsExceptionIfUninitializedWithoutLazyGhost()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedObjectProperty::$privateUninitialized" is not readable because it is typed "DateTimeInterface". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue(new UninitializedObjectProperty(), 'privateUninitialized');
    }

    #[DataProvider('voidAccessorProvider')]
    public function testIgnoreVoidAccessor(string $property, mixed $value)
    {
        $object = new TestIgnoreVoidAccessor();
        if (null === $value) {
            $this->expectException(NoSuchPropertyException::class);
        }

        $this->assertSame(
            $value,
            $this->propertyAccessor->getValue($object, $property),
        );
    }

    public static function voidAccessorProvider()
    {
        return [
            ['setValue', false],
            ['setterValue', false],
            ['neverValue', false],
            ['normalValue', false],
            ['undefinedValue', null],
        ];
    }

    public function testGetValuePropertyThrowsExceptionIfUninitializedWithLazyGhost()
    {
        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedObjectProperty::$uninitialized" is not readable because it is typed "DateTimeInterface". You should initialize it or declare a default value instead.');

        $lazyGhost = $this->createUninitializedObjectPropertyGhost();

        $this->propertyAccessor->getValue($lazyGhost, 'uninitialized');
    }

    public function testGetValueGetterThrowsExceptionIfUninitializedWithLazyGhost()
    {
        $lazyGhost = $this->createUninitializedObjectPropertyGhost();

        $this->expectException(UninitializedPropertyException::class);
        $this->expectExceptionMessage('The property "Symfony\Component\PropertyAccess\Tests\Fixtures\UninitializedObjectProperty::$privateUninitialized" is not readable because it is typed "DateTimeInterface". You should initialize it or declare a default value instead.');

        $this->propertyAccessor->getValue($lazyGhost, 'privateUninitialized');
    }

    public function testIsReadableWithMissingPropertyAndLazyGhost()
    {
        $lazyGhost = $this->createUninitializedObjectPropertyGhost();

        $this->assertFalse($this->propertyAccessor->isReadable($lazyGhost, 'dummy'));
    }

    public function testIsWritableDoesNotInitializeLazyGhost()
    {
        $class = new \ReflectionClass(TypeHinted::class);
        $lazyGhost = $class->newLazyGhost(static fn () => null);

        $this->assertTrue($this->propertyAccessor->isWritable($lazyGhost, 'dateMutable'));
        $this->assertFalse($this->propertyAccessor->isWritable($lazyGhost, 'dummy'));
        $this->assertTrue($class->isUninitializedLazyObject($lazyGhost));
    }

    public function testSetValueOfMissingPropertyDoesNotInitializeLazyGhost()
    {
        $class = new \ReflectionClass(TypeHinted::class);
        $lazyGhost = $class->newLazyGhost(static fn () => null);
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::MAGIC_GET | PropertyAccessor::MAGIC_SET, PropertyAccessor::DO_NOT_THROW);

        $propertyAccessor->setValue($lazyGhost, 'dummy', 'Baz');

        $this->assertTrue($class->isUninitializedLazyObject($lazyGhost));
    }

    private function createUninitializedObjectPropertyGhost(): UninitializedObjectProperty
    {
        return new \ReflectionClass(UninitializedObjectProperty::class)->newLazyGhost(static fn () => null);
    }

    public function testIsWritableWithAsymmetricVisibility()
    {
        $object = new AsymmetricVisibility();

        $this->assertTrue($this->propertyAccessor->isWritable($object, 'publicPublic'));
        $this->assertFalse($this->propertyAccessor->isWritable($object, 'publicProtected'));
        $this->assertFalse($this->propertyAccessor->isWritable($object, 'publicPrivate'));
        $this->assertFalse($this->propertyAccessor->isWritable($object, 'privatePrivate'));
        $this->assertFalse($this->propertyAccessor->isWritable($object, 'virtualNoSetHook'));
        $this->assertTrue($this->propertyAccessor->isWritable($object, 'virtualNoGetHook'));
    }

    public function testIsReadableWithAsymmetricVisibility()
    {
        $object = new AsymmetricVisibility();

        $this->assertTrue($this->propertyAccessor->isReadable($object, 'publicPublic'));
        $this->assertTrue($this->propertyAccessor->isReadable($object, 'publicProtected'));
        $this->assertTrue($this->propertyAccessor->isReadable($object, 'publicPrivate'));
        $this->assertFalse($this->propertyAccessor->isReadable($object, 'privatePrivate'));
        $this->assertTrue($this->propertyAccessor->isReadable($object, 'virtualNoSetHook'));
        $this->assertFalse($this->propertyAccessor->isReadable($object, 'virtualNoGetHook'));
    }

    public function testGetValueOnWriteOnlyVirtualPropertyThrows()
    {
        $object = new AsymmetricVisibility();

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->getValue($object, 'virtualNoGetHook');
    }

    public function testGetValueOnWriteOnlyVirtualPropertyIgnoresInvalidProperty()
    {
        $object = new AsymmetricVisibility();
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW);

        $this->assertNull($propertyAccessor->getValue($object, 'virtualNoGetHook'));
    }

    public function testGetValueOnWriteOnlyVirtualPropertyWithCustomExtractor()
    {
        $object = new AsymmetricVisibility();
        $readInfoExtractor = $this->createStub(PropertyReadInfoExtractorInterface::class);
        $readInfoExtractor->method('getReadInfo')->willReturn(new PropertyReadInfo(PropertyReadInfo::TYPE_PROPERTY, 'virtualNoGetHook', PropertyReadInfo::VISIBILITY_PUBLIC, false, true));

        $ignoringAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW, null, $readInfoExtractor);
        $this->assertNull($ignoringAccessor->getValue($object, 'virtualNoGetHook'));

        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, null, $readInfoExtractor);
        $this->assertFalse($propertyAccessor->isReadable($object, 'virtualNoGetHook'));

        $this->expectException(NoSuchPropertyException::class);

        $propertyAccessor->getValue($object, 'virtualNoGetHook');
    }

    public function testGetValueReadsUntypedVirtualPropertyThatReturnsNull()
    {
        $object = new UntypedVirtualProperty();

        $this->assertTrue($this->propertyAccessor->isReadable($object, 'virtualNull'));
        $this->assertNull($this->propertyAccessor->getValue($object, 'virtualNull'));
    }

    public function testSetNestedValueOfArraysThatCannotBeReferenced()
    {
        $object = new UnreferenceableArrays();

        $this->propertyAccessor->setValue($object, 'withSetter[foo][bar]', 2);
        $this->propertyAccessor->setValue($object, 'withSetter[baz]', 3);
        $this->assertSame(['foo' => ['bar' => 2], 'baz' => 3], $object->withSetter);

        $this->propertyAccessor->setValue($object, 'withSetHook[foo][bar]', 2);
        $this->propertyAccessor->setValue($object, 'withSetHook[BAZ]', 3);
        $this->assertSame(['foo' => ['bar' => 2], 'baz' => 3], $object->withSetHook);

        $this->propertyAccessor->setValue($object, 'withReferenceHook[foo][bar]', 2);
        $this->assertSame(['foo' => ['bar' => 2]], $object->withReferenceHook);

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'notWritable[foo][bar]'));

        $this->expectException(NoSuchPropertyException::class);

        $this->propertyAccessor->setValue($object, 'notWritable[foo][bar]', 2);
    }

    public function testGetValueOnStaticPropertyThrows()
    {
        $object = new TestClassStaticProperty();
        $parent = new \stdClass();
        $parent->child = $object;

        $this->assertFalse($this->propertyAccessor->isReadable($object, 'staticProperty'));
        $this->assertFalse($this->propertyAccessor->isReadable($parent, 'child.staticProperty'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage(\sprintf('The property "staticProperty" in class "%s" is static.', TestClassStaticProperty::class));

        $this->propertyAccessor->getValue($object, 'staticProperty');
    }

    public function testSetValueOnStaticPropertyThrows()
    {
        $object = new TestClassStaticProperty();

        $this->assertFalse($this->propertyAccessor->isWritable($object, 'staticProperty'));

        try {
            $this->propertyAccessor->setValue($object, 'staticProperty', 'instance');
            $this->fail('Writing a static property from an instance should throw.');
        } catch (NoSuchPropertyException $e) {
            $this->assertSame(\sprintf('The property "staticProperty" in class "%s" is static.', TestClassStaticProperty::class), $e->getMessage());
        }

        $this->assertSame('static', TestClassStaticProperty::$staticProperty);
        $this->assertSame([], get_object_vars($object));
    }

    public function testSetValueIgnoresStaticPropertyIfExceptionIsDisabled()
    {
        $this->propertyAccessor = PropertyAccess::createPropertyAccessorBuilder()->disableExceptionOnInvalidPropertyPath()->getPropertyAccessor();
        $object = new TestClassStaticProperty();

        $this->propertyAccessor->setValue($object, 'staticProperty', 'instance');

        $this->assertSame('static', TestClassStaticProperty::$staticProperty);
        $this->assertSame([], get_object_vars($object));
    }

    public function testStaticPropertyIsAccessedThroughItsAccessorsOrMagicMethods()
    {
        $object = new TestClassStaticPropertyWithAccessors();

        $this->assertSame('from-getter', $this->propertyAccessor->getValue($object, 'staticProperty'));
        $this->propertyAccessor->setValue($object, 'staticProperty', 'instance');
        $this->assertSame(['instance'], $object->written);

        $object = new TestClassStaticPropertyWithMagicMethods();

        $this->assertSame('from-magic', $this->propertyAccessor->getValue($object, 'staticProperty'));
        $this->propertyAccessor->setValue($object, 'staticProperty', 'instance');
        $this->assertSame(['instance'], $object->written);
        $this->assertSame('static', TestClassStaticPropertyWithMagicMethods::$staticProperty);
    }

    public function testStaticPropertyIsNotAccessedThroughDisabledMagicMethods()
    {
        $propertyAccessor = new PropertyAccessor(0);
        $object = new TestClassStaticPropertyWithMagicMethods();

        $this->assertFalse($propertyAccessor->isReadable($object, 'staticProperty'));
        $this->assertFalse($propertyAccessor->isWritable($object, 'staticProperty'));

        try {
            $propertyAccessor->setValue($object, 'staticProperty', 'instance');
            $this->fail('Writing a static property from an instance should throw when __set() is disabled.');
        } catch (NoSuchPropertyException $e) {
            $this->assertSame(\sprintf('The property "staticProperty" in class "%s" is static.', TestClassStaticPropertyWithMagicMethods::class), $e->getMessage());
        }

        $this->assertSame([], $object->written);
    }

    public function testUntypedStaticPropertyIsReadThroughMagicGet()
    {
        $object = new class {
            public static $staticProperty = 'static';

            public function __get(string $name): mixed
            {
                return 'from-magic';
            }
        };

        $this->assertTrue($this->propertyAccessor->isReadable($object, 'staticProperty'));
        $this->assertSame('from-magic', $this->propertyAccessor->getValue($object, 'staticProperty'));
    }

    public function testStaticPropertyOfArrayObjectWithArrayAsPropsIsAccessedAsArrayKey()
    {
        $object = new TestClassStaticPropertyArrayObject(['staticProperty' => 'array'], \ArrayObject::ARRAY_AS_PROPS);

        $this->assertTrue($this->propertyAccessor->isReadable($object, 'staticProperty'));
        $this->assertTrue($this->propertyAccessor->isWritable($object, 'staticProperty'));
        $this->assertSame('array', $this->propertyAccessor->getValue($object, 'staticProperty'));

        $this->propertyAccessor->setValue($object, 'staticProperty', 'instance');

        $this->assertSame(['staticProperty' => 'instance'], $object->getArrayCopy());
        $this->assertSame('static', TestClassStaticPropertyArrayObject::$staticProperty);
    }

    public function testGetValueOnPropertyThatIsNotPubliclyReadableThrows()
    {
        $object = new TestClass('Bernhard');
        $readInfoExtractor = $this->createStub(PropertyReadInfoExtractorInterface::class);
        $readInfoExtractor->method('getReadInfo')->willReturn(new PropertyReadInfo(PropertyReadInfo::TYPE_PROPERTY, 'privateProperty', PropertyReadInfo::VISIBILITY_PRIVATE, false, false));
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, null, $readInfoExtractor);

        $this->assertFalse($propertyAccessor->isReadable($object, 'privateProperty'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage(\sprintf('The property "privateProperty" in class "%s" is not publicly readable.', TestClass::class));

        $propertyAccessor->getValue($object, 'privateProperty');
    }

    #[DataProvider('setValueWithAsymmetricVisibilityDataProvider')]
    public function testSetValueWithAsymmetricVisibility(string $propertyPath, ?string $expectedException)
    {
        $object = new AsymmetricVisibility();

        if ($expectedException) {
            $this->expectException($expectedException);
        } else {
            $this->expectNotToPerformAssertions();
        }

        $this->propertyAccessor->setValue($object, $propertyPath, true);
    }

    /**
     * @return iterable<array{0: string, 1: class-string|null}>
     */
    public static function setValueWithAsymmetricVisibilityDataProvider(): iterable
    {
        yield ['publicPublic', null];
        yield ['publicProtected', NoSuchPropertyException::class];
        yield ['publicPrivate', NoSuchPropertyException::class];
        yield ['privatePrivate', NoSuchPropertyException::class];
        yield ['virtualNoSetHook', NoSuchPropertyException::class];
        yield ['virtualNoGetHook', null];
    }

    public function testSetValueWithAsymmetricVisibilityIgnoresInvalidProperty()
    {
        $object = new AsymmetricVisibility();
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW);

        $propertyAccessor->setValue($object, 'publicPrivate', true);

        $this->assertNull($object->publicPrivate);
    }

    public function testReadonlyPropertyIsWritableUntilInitialized()
    {
        $object = new ReadonlyPublicSet();
        $writeInfoExtractor = $this->createStub(PropertyWriteInfoExtractorInterface::class);
        $writeInfoExtractor->method('getWriteInfo')->willReturn(new PropertyWriteInfo(PropertyWriteInfo::TYPE_PROPERTY, 'publicSet', PropertyWriteInfo::VISIBILITY_PUBLIC, false));
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::THROW_ON_INVALID_PROPERTY_PATH, null, null, $writeInfoExtractor);

        $this->assertTrue($propertyAccessor->isWritable($object, 'publicSet'));

        $propertyAccessor->setValue($object, 'publicSet', null);

        $this->assertNull($object->publicSet);
        $this->assertFalse($propertyAccessor->isWritable($object, 'publicSet'));

        $this->expectException(NoSuchPropertyException::class);
        $this->expectExceptionMessage(\sprintf('The property "publicSet" in class "%s" is readonly and already initialized.', ReadonlyPublicSet::class));

        $propertyAccessor->setValue($object, 'publicSet', 'value');
    }

    public function testSetValueOnInitializedReadonlyPropertyIgnoresInvalidProperty()
    {
        $object = new ReadonlyPublicSet();
        $object->publicSet = 'value';
        $writeInfoExtractor = $this->createStub(PropertyWriteInfoExtractorInterface::class);
        $writeInfoExtractor->method('getWriteInfo')->willReturn(new PropertyWriteInfo(PropertyWriteInfo::TYPE_PROPERTY, 'publicSet', PropertyWriteInfo::VISIBILITY_PUBLIC, false));
        $propertyAccessor = new PropertyAccessor(PropertyAccessor::DISALLOW_MAGIC_METHODS, PropertyAccessor::DO_NOT_THROW, null, null, $writeInfoExtractor);

        $propertyAccessor->setValue($object, 'publicSet', 'other');

        $this->assertSame('value', $object->publicSet);
    }

    public function testCustomPropertyPathImplementation()
    {
        $array = ['foo.bar' => ['baz' => 'value']];
        $path = new CustomPropertyPath(['foo.bar', 'baz']);

        $this->assertSame('value', $this->propertyAccessor->getValue($array, $path));
        $this->assertTrue($this->propertyAccessor->isReadable($array, $path));
        $this->assertTrue($this->propertyAccessor->isWritable($array, $path));

        $this->propertyAccessor->setValue($array, $path, 'updated');
        $this->assertSame(['foo.bar' => ['baz' => 'updated']], $array);
    }

    public function testCustomPropertyPathOnArrayAccessObject()
    {
        $object = new \ArrayObject(['foo' => 'value']);
        $path = new CustomPropertyPath(['foo']);

        $this->assertSame('value', $this->propertyAccessor->getValue($object, $path));
        $this->assertTrue($this->propertyAccessor->isReadable($object, $path));
        $this->assertTrue($this->propertyAccessor->isWritable($object, $path));

        $this->propertyAccessor->setValue($object, $path, 'updated');
        $this->assertSame(['foo' => 'updated'], $object->getArrayCopy());
    }

    public function testCustomPropertyPathDoesNotUseStdClassPropertyWithDot()
    {
        $object = new \stdClass();
        $object->{'foo.bar'} = 'value';
        $path = new CustomPropertyPath(['foo.bar']);

        $this->assertFalse($this->propertyAccessor->isReadable($object, $path));
        $this->assertFalse($this->propertyAccessor->isWritable($object, $path));

        try {
            $this->propertyAccessor->setValue($object, $path, 'updated');
        } catch (NoSuchIndexException) {
        }

        $this->assertSame('value', $object->{'foo.bar'});

        $this->expectException(NoSuchIndexException::class);
        $this->expectExceptionMessage('Cannot read index "foo.bar" from object of type "stdClass" because it doesn\'t implement \ArrayAccess.');

        $this->propertyAccessor->getValue($object, $path);
    }
}
