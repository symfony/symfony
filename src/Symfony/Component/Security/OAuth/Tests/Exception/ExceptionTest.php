<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\OAuth\Tests\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\OAuth\Exception\ExceptionInterface;
use Symfony\Component\Security\OAuth\Exception\InvalidArgumentException;
use Symfony\Component\Security\OAuth\Exception\InvalidTokenResponseException;
use Symfony\Component\Security\OAuth\Exception\LogicException;

class ExceptionTest extends TestCase
{
    /**
     * The classes deprecated in security-http threw the SPL exceptions, which code catching them still expects.
     */
    #[DataProvider('provideExceptions')]
    public function testExtendsTheSplException(string $exception, string $splException)
    {
        $this->assertTrue(is_subclass_of($exception, $splException));
        $this->assertTrue(is_subclass_of($exception, ExceptionInterface::class));
    }

    public static function provideExceptions(): iterable
    {
        yield [InvalidArgumentException::class, \InvalidArgumentException::class];
        yield [LogicException::class, \LogicException::class];
        yield [InvalidTokenResponseException::class, \RuntimeException::class];
    }
}
