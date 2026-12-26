<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Audio;
use Symfony\Component\Validator\Constraints\Bic;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\NoSuspiciousCharacters;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\Video;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Tests\Fixtures\ClassConstraint;
use Symfony\Component\Validator\Tests\Fixtures\ConstraintA;
use Symfony\Component\Validator\Tests\Fixtures\CustomRegex;

class ConstraintTest extends TestCase
{
    public function testAddDefaultGroupAddsGroup()
    {
        $constraint = new ConstraintA(null, null, ['Default']);
        $constraint->addImplicitGroupName('Foo');
        $this->assertEquals(['Default', 'Foo'], $constraint->groups);
    }

    public function testGetTargetsCanBeString()
    {
        $constraint = new ClassConstraint();

        $this->assertEquals('class', $constraint->getTargets());
    }

    public function testGetTargetsCanBeArray()
    {
        $constraint = new ConstraintA();

        $this->assertEquals(['property', 'class'], $constraint->getTargets());
    }

    public function testSerialize()
    {
        $constraint = new ConstraintA('foo', 'bar');

        $restoredConstraint = unserialize(serialize($constraint));

        $this->assertEquals($constraint, $restoredConstraint);
    }

    public function testSerializeInitializesGroupsOptionToDefault()
    {
        $constraint = new ConstraintA('foo', 'bar');

        $constraint = unserialize(serialize($constraint));

        $expected = new ConstraintA('foo', 'bar', ['Default']);

        $this->assertEquals($expected, $constraint);
    }

    public function testSerializeKeepsCustomGroups()
    {
        $constraint = new ConstraintA('foo', 'bar', ['MyGroup']);

        $constraint = unserialize(serialize($constraint));

        $this->assertSame(['MyGroup'], $constraint->groups);
    }

    public function testGetErrorNameForUnknownCode()
    {
        $this->expectException(InvalidArgumentException::class);
        Constraint::getErrorName(1);
    }

    /**
     * @param class-string<Constraint> $class
     */
    #[DataProvider('provideErrorCodes')]
    public function testGetErrorNameReturnsTheConstantName(string $class, string $constant)
    {
        $this->assertSame($constant, $class::getErrorName(\constant($class.'::'.$constant)));
    }

    public static function provideErrorCodes(): iterable
    {
        yield [NoSuspiciousCharacters::class, 'HIDDEN_OVERLAY_ERROR'];
        yield [Bic::class, 'INVALID_IBAN_COUNTRY_CODE_ERROR'];
        yield [Uuid::class, 'INVALID_TIME_BASED_VERSION_ERROR'];
        yield [Image::class, 'INVALID_EXTENSION_ERROR'];
        yield [Image::class, 'FILENAME_INVALID_CHARACTERS'];
        yield [Video::class, 'INVALID_EXTENSION_ERROR'];
        yield [Video::class, 'FILENAME_INVALID_CHARACTERS'];
        yield [Audio::class, 'INVALID_EXTENSION_ERROR'];
        yield [Audio::class, 'FILENAME_INVALID_CHARACTERS'];
    }

    public function testChildConstraintCanSatisfyRequiredOptionsOfParent()
    {
        $constraint = new CustomRegex();

        $this->assertSame('/^xxxxx$/', $constraint->pattern);
    }
}
