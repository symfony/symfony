<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ValidatorBuilder;

class ValidValidatorTest extends TestCase
{
    public function testPropertyPathsArePassedToNestedContexts()
    {
        $validatorBuilder = new ValidatorBuilder();
        $validator = $validatorBuilder->enableAttributeMapping()->getValidator();

        $violations = $validator->validate(new Foo(), null, ['nested']);

        $this->assertCount(1, $violations);
        $this->assertSame('fooBar.fooBarBaz.foo', $violations->get(0)->getPropertyPath());
    }

    public function testNullValues()
    {
        $validatorBuilder = new ValidatorBuilder();
        $validator = $validatorBuilder->enableAttributeMapping()->getValidator();

        $foo = new Foo();
        $foo->fooBar = null;
        $violations = $validator->validate($foo, null, ['nested']);

        $this->assertCount(0, $violations);
    }

    public function testTraverseFalseWithGroups()
    {
        $validatorBuilder = new ValidatorBuilder();
        $validator = $validatorBuilder->enableAttributeMapping()->getValidator();

        $violations = $validator->validate(new FooTraversables(), null, ['nested']);

        $this->assertCount(1, $violations);
        $this->assertSame('traversed[0].foo', $violations->get(0)->getPropertyPath());
    }
}

class Foo
{
    #[Assert\Valid(groups: ['nested'])]
    public $fooBar;

    public function __construct()
    {
        $this->fooBar = new FooBar();
    }
}

class FooBar
{
    #[Assert\Valid(groups: ['nested'])]
    public $fooBarBaz;

    public function __construct()
    {
        $this->fooBarBaz = new FooBarBaz();
    }
}

class FooBarBaz
{
    #[Assert\NotBlank(groups: ['nested'])]
    public $foo;
}

class FooTraversables
{
    #[Assert\Valid(groups: ['nested'])]
    public \ArrayObject $traversed;

    #[Assert\Valid(groups: ['nested'], traverse: false)]
    public \ArrayObject $notTraversed;

    public function __construct()
    {
        $this->traversed = new \ArrayObject([new FooBarBaz()]);
        $this->notTraversed = new \ArrayObject([new FooBarBaz()]);
    }
}
