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

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\Constraints\NoRestrictedData;
use Symfony\Component\Validator\Exception\LogicException;

#[RunTestsInSeparateProcesses]
final class NoRestrictedDataWithoutPropertyAccessTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ClassExistsMock::register(NoRestrictedData::class);
        ClassExistsMock::withMockedClasses([PropertyAccess::class => false]);
    }

    public static function tearDownAfterClass(): void
    {
        ClassExistsMock::withMockedClasses([]);
    }

    public function testWordsDoNotRequirePropertyAccess()
    {
        $this->assertSame(['Acme'], new NoRestrictedData(['Acme'])->words);
    }

    public function testPropertyPathsRequirePropertyAccess()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Validator\Constraints\NoRestrictedData" constraint requires the Symfony PropertyAccess component to use the "propertyPaths" option. Try running "composer require symfony/property-access".');

        new NoRestrictedData(null, ['username']);
    }
}
