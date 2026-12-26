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
use Symfony\Component\Validator\Constraints\NoRestrictedData;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Loader\AttributeLoader;

class NoRestrictedDataTest extends TestCase
{
    public function testConstructor()
    {
        $constraint = new NoRestrictedData(['Acme'], ['username', 'email'], 'Choose another password.');

        $this->assertSame(['Acme'], $constraint->words);
        $this->assertSame(['username', 'email'], $constraint->propertyPaths);
        $this->assertSame('Choose another password.', $constraint->message);
    }

    public function testDefaultMessage()
    {
        $this->assertSame('This password contains personal information or a forbidden word. Please use another password.', new NoRestrictedData(['Acme'])->message);
    }

    public function testWordsOrPropertyPathsAreRequired()
    {
        $this->expectException(ConstraintDefinitionException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Validator\Constraints\NoRestrictedData" constraint requires at least one of the "words" or "propertyPaths" options.');

        new NoRestrictedData([], []);
    }

    public function testAttributes()
    {
        $metadata = new ClassMetadata(NoRestrictedDataDummy::class);
        new AttributeLoader()->loadClassMetadata($metadata);

        [$constraint] = $metadata->getPropertyMetadata('password')[0]->getConstraints();

        $this->assertInstanceOf(NoRestrictedData::class, $constraint);
        $this->assertSame(['Acme'], $constraint->words);
        $this->assertSame(['username'], $constraint->propertyPaths);
    }
}

class NoRestrictedDataDummy
{
    #[NoRestrictedData(['Acme'], ['username'])]
    public string $password = '';
}
