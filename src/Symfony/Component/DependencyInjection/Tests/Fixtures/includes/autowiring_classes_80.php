<?php

namespace Symfony\Component\DependencyInjection\Tests\Compiler;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AsTagDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Service\Attribute\Required;

class AutowireSetter
{
    #[Required]
    public function setFoo(Foo $foo): void
    {
    }
}

class AutowireWither
{
    #[Required]
    public function withFoo(Foo $foo): static
    {
        return $this;
    }
}

class AutowirePrioritizedSetters
{
    #[Required(priority: -10)]
    public function setLow(Foo $foo): void
    {
    }

    #[Required]
    public function setFoo(Foo $foo): void
    {
    }

    #[Required]
    public function setBar(Foo $foo): void
    {
    }

    #[Required(priority: 10)]
    public function setHigh(Foo $foo): void
    {
    }

    #[Required]
    public function withFoo(Foo $foo): static
    {
        return $this;
    }

    #[Required(priority: 10)]
    public function withBar(Foo $foo): static
    {
        return $this;
    }
}

class AutowireProperty
{
    #[Required]
    public Foo $foo;
}

class AutowirePropertyWithTarget
{
    #[Required]
    #[Target('foo.target')]
    public Foo $foo;
}

class AutowireReadonlyProperty
{
    #[Required]
    public readonly Foo $foo;
}

class AutowirePrivateProperty
{
    #[Required]
    private Foo $foo;
}

#[\Attribute(\Attribute::TARGET_PARAMETER)]
class CustomAutowire extends Autowire
{
    public function __construct(string $parameter)
    {
        parent::__construct(param: $parameter);
    }
}

class AutowireAttribute
{
    public function __construct(
        #[Autowire(service: 'some.id')]
        public \stdClass $service,
        #[Autowire(expression: "parameter('some.parameter')")]
        public string $expression,
        #[Autowire(value: '%some.parameter%/bar')]
        public string $value,
        #[Autowire(value: '%null.parameter%')]
        public ?string $nullableValue,
        #[Autowire('@some.id')]
        public \stdClass $serviceAsValue,
        #[Autowire("@=parameter('some.parameter')")]
        public string $expressionAsValue,
        #[Autowire('bar')]
        public string $rawValue,
        #[Autowire('@@bar')]
        public string $escapedRawValue,
        #[CustomAutowire('some.parameter')]
        public string $customAutowire,
        #[Autowire(service: 'invalid.id')]
        public ?\stdClass $invalid = null,
    ) {
    }
}

class AutowireAttributeNullFallback
{
    public function __construct(
        #[Autowire('%required.parameter%')]
        public string $required,
        #[Autowire('%optional.parameter%')]
        public ?string $optional = null,
    ) {
    }
}

class AutowireAttributeEnv
{
    public function __construct(
        #[Autowire(env: 'ENABLED')]
        public bool $enabled,
        #[Autowire(env: 'OPTIONAL')]
        public ?string $optional = null,
        #[Autowire(env: 'UNTYPED')]
        public $untyped = null,
    ) {
    }
}

interface AsDecoratorInterface
{
}

class AsDecoratorFoo implements AsDecoratorInterface
{
}

#[AsDecorator(decorates: AsDecoratorFoo::class, priority: 10)]
class AsDecoratorBar10 implements AsDecoratorInterface
{
    public function __construct(string $arg1, #[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: AsDecoratorFoo::class, priority: 20)]
class AsDecoratorBar20 implements AsDecoratorInterface
{
    public function __construct(string $arg1, #[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: AsDecoratorFoo::class, within: AsDecoratorBar10::class)]
class AsDecoratorWithinBar10 implements AsDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: AsDecoratorFoo::class, priority: 20, around: AsDecoratorBar20::class)]
class AsDecoratorAroundBar20 implements AsDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: \NonExistent::class, onInvalid: ContainerInterface::NULL_ON_INVALID_REFERENCE)]
class AsDecoratorBaz implements AsDecoratorInterface
{
    public function __construct(#[AutowireDecorated] ?AsDecoratorInterface $inner = null)
    {
    }
}

class AsDecoratorMultipleFoo implements AsDecoratorInterface
{
}

class AsDecoratorMultipleBar implements AsDecoratorInterface
{
}

#[AsDecorator(decorates: AsDecoratorMultipleFoo::class)]
#[AsDecorator(decorates: AsDecoratorMultipleBar::class)]
class AsDecoratorMultiple implements AsDecoratorInterface
{
    public function __construct(string $arg1, #[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: AsDecoratorMultipleFoo::class, around: 'app.multiple')]
class AsDecoratorAroundMultiple implements AsDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsDecoratorInterface $inner)
    {
    }
}

#[AsDecorator(decorates: AsDecoratorFoo::class)]
class AutowireNestedAttributes implements AsDecoratorInterface
{
    public function __construct(
        #[Autowire([
            'decorated' => new AutowireDecorated(),
            'iterator' => new AutowireIterator('foo'),
            'locator' => new AutowireLocator('foo'),
            'service' => new Autowire(service: 'bar'),
        ])] array $options)
    {
    }
}

class LazyServiceAttributeAutowiring
{
    public function __construct(#[Lazy] A $a)
    {
    }
}

class LazyServiceAttributeWithInterfaceAutowiring
{
    public function __construct(#[Lazy(LazyProxyTestInterface::class)] FinalLazyProxyImplementation $impl)
    {
    }
}

class LazyServiceAttributeWithInterfaceOnUnionTypeAutowiring
{
    public function __construct(#[Lazy(LazyProxyTestInterface::class)] LazyProxyTestInterface|AInterface $impl)
    {
    }
}

class LazyServiceAttributeWithInterfaceOnIntersectionTypeAutowiring
{
    public function __construct(#[Lazy(LazyProxyTestInterface::class)] LazyProxyTestInterface&AInterface $impl)
    {
    }
}

class LazyAutowireServiceAttributesAutowiring
{
    public function __construct(#[Lazy, Autowire(lazy: true)] A $a)
    {
    }
}

class LazyAutowireServiceAttributeOnUntypedArgument
{
    public function __construct(#[Autowire(service: 'a', lazy: true)] $a)
    {
    }
}

class AutowireInlineAttributesBar
{
    public function __construct(Foo $foo, string $someString)
    {
    }
}

class AutowireInlineAttributes1
{
    public function __construct(
        #[AutowireInline(AutowireInlineAttributesBar::class, [
            '$someString' => 'testString',
            '$foo' => new Foo(),
        ])]
        public AutowireInlineAttributesBar $inlined,
    ) {
    }
}

class AutowireInlineAttributes2
{
    public function __construct(
        #[AutowireInline(AutowireInlineAttributesBar::class, [
            new Foo(),
            'testString',
        ])]
        public AutowireInlineAttributesBar $inlined,
        public int $bar,
    ) {
    }
}

class AutowireInlineAttributes3
{
    public function __construct(
        #[AutowireInline(
            parent: 'autowire_inline2',
            arguments: [
                'index_1' => 345,
            ],
        )]
        public AutowireInlineAttributes2 $inlined,
    ) {
    }
}

class AutowireInlineMissingArguments
{
    public function __construct(
        #[AutowireInline(AutowireInlineAttributesBar::class)]
        public AutowireInlineAttributesBar $inlined,
    ) {
    }
}

class AutowireInlineSelfReference
{
    public function __construct(
        #[AutowireInline(self::class)]
        public self $inlined,
    ) {
    }
}

class AutowireInlineCircularReference1
{
    public function __construct(
        #[AutowireInline(AutowireInlineCircularReference2::class)]
        public AutowireInlineCircularReference2 $inlined2,
    ) {
    }
}

class AutowireInlineCircularReference2
{
    public function __construct(
        #[AutowireInline(AutowireInlineCircularReference1::class)]
        public AutowireInlineCircularReference1 $inlined1,
    ) {
    }
}

class AutowireInlineFiniteRecursion
{
    public function __construct(
        #[AutowireInline(self::class, [new AutowireInline(self::class, [null])])]
        public ?self $inlined,
    ) {
    }
}

class AutowireInlineMethodArgument
{
    public function add(
        #[AutowireInline(Foo::class)]
        Foo $foo,
    ): void {
    }
}

class NestedAutowireInlineAttribute
{
    public function __construct(
        #[AutowireInline(
            AutowireInlineAttributesBar::class,
            arguments: [
                new AutowireInline(Foo::class),
                'testString',
            ],
        )]
        public AutowireInlineAttributesBar $inlined,
    ) {
    }
}

interface AsTagDecoratorInterface
{
}

class AsTagDecoratorFoo implements AsTagDecoratorInterface
{
}

class AsTagDecoratorBar implements AsTagDecoratorInterface
{
}

#[AsTagDecorator('test.tag')]
class AsTagDecoratorService implements AsTagDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsTagDecoratorInterface $inner)
    {
    }
}

#[AsTagDecorator(tag: 'test.tag', around: AsTagDecoratorService::class)]
class AsTagDecoratorAroundService implements AsTagDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsTagDecoratorInterface $inner)
    {
    }
}

#[AsTagDecorator(tag: 'test.tag', around: 'app.tag_decorator')]
class AsTagDecoratorAroundServiceId implements AsTagDecoratorInterface
{
    public function __construct(#[AutowireDecorated] AsTagDecoratorInterface $inner)
    {
    }
}
