<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarExporter\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\VarExporter\Exception\LogicException;
use Symfony\Component\VarExporter\ProxyHelper;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyGhost\RegularClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\AbstractHooked;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\AbstractProperties;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\AsymmetricVisibility;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\BaseProperties;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\ConcreteReadOnlyClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\FinalPublicClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\Hooked;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\Properties;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\PropertiesInterface;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\ReadOnlyClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\StringMagicGetClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\TestClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\TestOverwritePropClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\TestUnserializeClass;
use Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\TestWakeupClass;
use Symfony\Component\VarExporter\Tests\Fixtures\SimpleObject;

$errorHandler = set_error_handler(static function (int $errno, string $errstr) use (&$errorHandler) {
    if (\E_DEPRECATED === $errno && str_contains($errstr, 'serialize()')) {
        // We're testing if the component handles deprecated Serializable and __sleep/wakeup implementations well.
        // This kind of implementation triggers a deprecation warning that we explicitly want to ignore here.
        return true;
    }

    return $errorHandler ? $errorHandler(...\func_get_args()) : false;
});

try {
    foreach ([
        TestWakeupClass::class,
    ] as $class) {
        class_exists($class);
    }
} finally {
    restore_error_handler();
}

#[RequiresPhp('>=8.4.0')]
class LazyProxyTraitTest extends TestCase
{
    public function testGetter()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });

        $this->assertInstanceOf(TestClass::class, $proxy);
        $this->assertSame(0, $initCounter);
        $this->assertFalse($proxy->isLazyObjectInitialized());

        $dep1 = $proxy->getDep();
        $this->assertTrue($proxy->isLazyObjectInitialized());
        $this->assertSame(1, $initCounter);

        $this->assertTrue($proxy->resetLazyObject());
        $this->assertSame(1, $initCounter);

        $dep2 = $proxy->getDep();
        $this->assertSame(2, $initCounter);
        $this->assertNotSame($dep1, $dep2);
    }

    public function testInitialize()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });

        $this->assertSame(0, $initCounter);
        $this->assertFalse($proxy->isLazyObjectInitialized());

        $proxy->initializeLazyObject();
        $this->assertTrue($proxy->isLazyObjectInitialized());
        $this->assertSame(1, $initCounter);

        $proxy->initializeLazyObject();
        $this->assertSame(1, $initCounter);
    }

    public function testClone()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });

        $clone = clone $proxy;
        $this->assertSame(\PHP_VERSION_ID >= 80400 ? 1 : 0, $initCounter);

        $dep1 = $proxy->getDep();
        $this->assertSame(\PHP_VERSION_ID >= 80400 ? 1 : 1, $initCounter);

        $dep2 = $clone->getDep();
        $this->assertSame(\PHP_VERSION_ID >= 80400 ? 1 : 2, $initCounter);

        $this->assertSame(\PHP_VERSION_ID >= 80400, $dep1 === $dep2);
    }

    public function testUnserialize()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestUnserializeClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestUnserializeClass((object) ['hello' => 'world']);
        });

        $this->assertInstanceOf(TestUnserializeClass::class, $proxy);
        $this->assertSame(0, $initCounter);

        $copy = unserialize(serialize($proxy));
        $this->assertSame(1, $initCounter);
        $this->assertTrue($copy->isLazyObjectInitialized());
        $this->assertTrue($proxy->isLazyObjectInitialized());

        $this->assertFalse($copy->resetLazyObject());
        $this->assertTrue($copy->getDep()->wokeUp);
        $this->assertSame('world', $copy->getDep()->hello);
    }

    public function testWakeup()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestWakeupClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestWakeupClass((object) ['hello' => 'world']);
        });

        $this->assertInstanceOf(TestWakeupClass::class, $proxy);
        $this->assertSame(0, $initCounter);

        $copy = unserialize(serialize($proxy));
        $this->assertSame(1, $initCounter);

        $this->assertFalse($copy->resetLazyObject());
        $this->assertTrue($copy->getDep()->wokeUp);
        $this->assertSame('world', $copy->getDep()->hello);
    }

    public function testDestruct()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });

        unset($proxy);
        $this->assertSame(0, $initCounter);

        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });
        $dep = $proxy->getDep();
        $this->assertSame(1, $initCounter);
        unset($proxy);
        $this->assertTrue($dep->destructed);
    }

    public function testDynamicProperty()
    {
        $initCounter = 0;
        $proxy = $this->createLazyProxy(TestClass::class, static function () use (&$initCounter) {
            ++$initCounter;

            return new TestClass((object) ['hello' => 'world']);
        });

        $proxy->dynProp = 123;
        $this->assertSame(1, $initCounter);
        $this->assertSame(123, $proxy->dynProp);
        $this->assertTrue(isset($proxy->dynProp));
        $this->assertCount(1, (array) $proxy);
        unset($proxy->dynProp);
        $this->assertFalse(isset($proxy->dynProp));
        $this->assertCount(1, (array) $proxy);
    }

    public function testStringMagicGet()
    {
        $proxy = $this->createLazyProxy(StringMagicGetClass::class, static fn () => new StringMagicGetClass());

        $this->assertSame('abc', $proxy->abc);
    }

    public function testVariadicArguments()
    {
        $obj = new class extends \stdClass {
            public function collect(...$args): array
            {
                return $args;
            }
        };
        $proxy = $this->createLazyProxy($obj::class, static fn () => $obj);

        foreach ([[], [1, 2], ['named' => 3], [1, 2, 'named' => 3]] as $args) {
            $this->assertSame($obj->collect(...$args), $proxy->collect(...$args));
        }
    }

    public function testVariadicArgumentsWithOptionalParameters()
    {
        $obj = new class extends \stdClass {
            public function collect($first = 'first', $second = 'second', ...$args): array
            {
                return [\func_get_args(), $args];
            }
        };
        $proxy = $this->createLazyProxy($obj::class, static fn () => $obj);

        foreach ([[], [1], [1, 2, 3, 4], ['named' => 3], ['second' => 2, 'named' => 3], [1, 2, 3, 'named' => 4]] as $args) {
            $this->assertSame($obj->collect(...$args), $proxy->collect(...$args));
        }
    }

    public function testFinalPublicClass()
    {
        $this->expectException(LogicException::class, 'Cannot generate lazy proxy: method "Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\FinalPublicClass::increment()" is final.');
        $this->createLazyProxy(FinalPublicClass::class, static fn () => new FinalPublicClass());
    }

    public function testOverwritePropClass()
    {
        $this->expectException(LogicException::class, 'Cannot generate lazy proxy: method "Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\FinalPublicClass::increment()" is final.');
        $this->createLazyProxy(TestOverwritePropClass::class, static fn () => new TestOverwritePropClass('123', 5));
    }

    public function testWither()
    {
        $obj = new class extends \stdClass {
            public $foo = 123;

            public function withFoo($foo): static
            {
                $clone = clone $this;
                $clone->foo = $foo;

                return $clone;
            }
        };
        $proxy = $this->createLazyProxy($obj::class, static fn () => $obj);

        $clone = $proxy->withFoo(234);
        $this->assertSame($clone::class, $proxy::class);
        $this->assertSame(234, $clone->foo);
        $this->assertSame(\PHP_VERSION_ID >= 80400 ? 123 : 234, $obj->foo);
    }

    public function testFluent()
    {
        $obj = new class extends \stdClass {
            public $foo = 123;

            public function setFoo($foo): static
            {
                $this->foo = $foo;

                return $this;
            }
        };
        $proxy = $this->createLazyProxy($obj::class, static fn () => $obj);

        $this->assertSame($proxy->setFoo(234), $proxy);
        $this->assertSame(234, $proxy->foo);
    }

    public function testIndirectModification()
    {
        $obj = new class extends \stdClass {
            public array $foo;
        };
        $proxy = $this->createLazyProxy($obj::class, static fn () => $obj);

        $proxy->foo[] = 123;

        $this->assertSame([123], $proxy->foo);
    }

    public function testReadOnlyClass()
    {
        if (\PHP_VERSION_ID < 80300) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Cannot generate lazy proxy with PHP < 8.3: class "Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy\ReadOnlyClass" is readonly.');
        }

        $proxy = $this->createLazyProxy(ReadOnlyClass::class, static fn () => new ConcreteReadOnlyClass(123));

        $this->assertSame(123, $proxy->foo);
    }

    public function testNormalization()
    {
        $object = $this->createLazyProxy(SimpleObject::class, static fn () => new SimpleObject());

        $loader = new AttributeLoader();
        $metadataFactory = new ClassMetadataFactory($loader);
        $serializer = new ObjectNormalizer($metadataFactory);

        $output = $serializer->normalize($object);

        $this->assertSame(['property' => 'property', 'method' => 'method'], $output);
    }

    public function testReinitRegularLazyProxy()
    {
        $object = $this->createLazyProxy(RegularClass::class, static fn () => new RegularClass(123));

        $this->assertSame(123, $object->foo);

        $object::createLazyProxy(static fn () => new RegularClass(234), $object);

        $this->assertSame(234, $object->foo);
    }

    #[RequiresPhp('>=8.3.0')]
    public function testReinitReadonlyLazyProxy()
    {
        $object = $this->createLazyProxy(ReadOnlyClass::class, static fn () => new ConcreteReadOnlyClass(123));

        $this->assertSame(123, $object->foo);

        $object::createLazyProxy(static fn () => new ConcreteReadOnlyClass(234), $object);

        $this->assertSame(234, $object->foo);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testConcretePropertyHooks()
    {
        $initialized = false;
        $object = $this->createLazyProxy(Hooked::class, static function () use (&$initialized) {
            $initialized = true;

            return new Hooked();
        });

        $this->assertSame(123, $object->notBacked);
        $this->assertTrue($initialized);
        $this->assertSame(234, $object->backed);
        $this->assertTrue($initialized);

        $initialized = false;
        $object = $this->createLazyProxy(Hooked::class, static function () use (&$initialized) {
            $initialized = true;

            return new Hooked();
        });

        $object->backed = 345;
        $this->assertTrue($initialized);
        $this->assertSame(345, $object->backed);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAbstractPropertyHooks()
    {
        $initialized = false;
        $object = $this->createLazyProxy(AbstractHooked::class, static function () use (&$initialized) {
            $initialized = true;

            return new class extends AbstractHooked {
                public string $foo = 'Foo';
                public string $bar = 'Bar';
            };
        });

        $this->assertSame('Foo', $object->foo);
        $this->assertSame('Bar', $object->bar);
        $this->assertTrue($initialized);

        $initialized = false;
        $object = $this->createLazyProxy(AbstractHooked::class, static function () use (&$initialized) {
            $initialized = true;

            return new class extends AbstractHooked {
                public string $foo = 'Foo';
                public string $bar = 'Bar';
            };
        });

        $this->assertSame('Bar', $object->bar);
        $this->assertSame('Foo', $object->foo);
        $this->assertTrue($initialized);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testAsymmetricVisibility()
    {
        $object = $this->createLazyProxy(AsymmetricVisibility::class, static fn () => new AsymmetricVisibility(123, 234));

        $this->assertSame(123, $object->foo);
        $this->assertSame(234, $object->getBar());

        $object = $this->createLazyProxy(AsymmetricVisibility::class, static fn () => new AsymmetricVisibility(123, 234));

        $this->assertSame(234, $object->getBar());
        $this->assertSame(123, $object->foo);
    }

    #[RequiresPhp('>=8.4.0')]
    #[DataProvider('provideProxiedTypesWithInterfaceProperties')]
    public function testInterfaceProperties(string $class, array $interfaces)
    {
        $real = new Properties();
        $object = $this->createLazyProxy($class, static fn () => $real, $interfaces);

        $this->assertTrue(isset($object->number));
        $this->assertSame(123, $object->number);
        $this->assertSame(['real'], $object->list);

        $object->list[] = 'appended';
        $this->assertSame(['real', 'appended'], $real->list);

        $object->list = ['written'];
        $this->assertSame(['written'], $real->list);
        $this->assertSame(['written'], $object->list);
    }

    public static function provideProxiedTypesWithInterfaceProperties(): iterable
    {
        yield 'interface' => [PropertiesInterface::class, []];
        yield 'class and interface' => [BaseProperties::class, [PropertiesInterface::class]];
        yield 'abstract class' => [AbstractProperties::class, []];
    }

    #[RequiresPhp('>=8.4.0')]
    #[DataProvider('provideProxiedTypesWithInterfaceProperties')]
    public function testPropertiesThatTheRealObjectRestricts(string $class, array $interfaces)
    {
        $object = $this->createLazyProxy($class, static fn () => new Properties(), $interfaces);

        $this->assertSame(1, $object->readOnly);
        $this->assertSame(2, $object->privateSet);
        $this->assertSame(3, $object->protectedSet);
        $this->assertSame(4, $object->getHook);
        $this->assertSame(5, $object->setHook);
        $this->assertSame(6, $object->undeclared);

        ++$object->setHook;
        $this->assertSame(6, $object->setHook);
    }

    #[RequiresPhp('>=8.4.0')]
    #[DataProvider('provideProxiedTypesWithInterfaceProperties')]
    public function testPropertiesOfUnserializedProxy(string $class, array $interfaces)
    {
        $object = unserialize(serialize($this->createLazyProxy($class, static fn () => new Properties(), $interfaces)));

        $this->assertSame(123, $object->number);
        $this->assertSame(['real'], $object->list);

        $object->list = ['written'];
        $this->assertSame(['written'], $object->initializeLazyObject()->list);

        unset($object->list);
        $this->assertFalse(isset($object->list));
        $this->assertFalse($object->resetLazyObject());
    }

    #[RequiresPhp('>=8.4.0')]
    public function testBackedPropertiesWithOnlyOneHook()
    {
        $real = new Properties();
        $object = $this->createLazyProxy(BaseProperties::class, static fn () => $real);

        $this->assertSame('base', $object->getHookOnly);
        $this->assertSame('base', $object->setHookOnly);

        $object->getHookOnly = 'written';
        $object->setHookOnly = 'written';
        $this->assertSame('written', $real->getHookOnly);
        $this->assertSame('written', $real->setHookOnly);
        $this->assertSame('written', $object->getHookOnly);
        $this->assertSame('written', $object->setHookOnly);

        $object->byRefHookOnly[] = 'appended';
        $this->assertSame(['base', 'appended'], $real->byRefHookOnly);
        $this->assertSame(['base', 'appended'], $object->byRefHookOnly);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testIndirectModificationInProtectedScope()
    {
        $real = new Properties();
        $object = $this->createLazyProxy(BaseProperties::class, static fn () => $real);

        (new Properties())->appendTo($object);

        $this->assertSame(['appended'], $real->protectedList);
    }

    public function testReadOnlyPropertyThatTheProxiedTypeDoesNotDeclare()
    {
        $real = new class(123) extends SimpleObject {
            public function __construct(
                public readonly int $foo,
            ) {
            }
        };
        $object = $this->createLazyProxy(SimpleObject::class, static fn () => $real);

        $this->assertSame(123, $object->foo);
    }

    public function testInternalClass()
    {
        $now = new \DateTimeImmutable();
        $initialized = false;
        $object = $this->createLazyProxy(\DateTimeImmutable::class, static function () use ($now, &$initialized) {
            $initialized = true;

            return $now;
        });

        $this->assertSame(date('Y'), $object->format('Y'));
        $this->assertTrue($initialized);
    }

    /**
     * @template T
     *
     * @param class-string<T>    $class
     * @param list<class-string> $interfaces
     *
     * @return T
     */
    protected function createLazyProxy(string $class, \Closure $initializer, array $interfaces = []): object
    {
        $r = new \ReflectionClass($class);
        $interfaces = \array_map(static fn ($interface) => new \ReflectionClass($interface), $interfaces);

        if (str_contains($class, "\0")) {
            $class = __CLASS__.'\\'.debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'].'_L'.$r->getStartLine();
            class_alias($r->name, $class);
        }
        $proxy = str_replace($r->name, $class, $r->isInterface() ? ProxyHelper::generateLazyProxy(null, [$r, ...$interfaces]) : ProxyHelper::generateLazyProxy($r, $interfaces));
        $class = str_replace('\\', '_', $class).'_'.md5($proxy);

        if (!class_exists($class, false)) {
            eval(($r->isReadOnly() ? 'readonly ' : '').'class '.$class.' '.$proxy);
        }

        return $class::createLazyProxy($initializer);
    }
}
