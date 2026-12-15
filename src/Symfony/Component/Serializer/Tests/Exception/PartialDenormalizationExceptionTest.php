<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Exception;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;

class PartialDenormalizationExceptionTest extends TestCase
{
    public function testExtraAttributesErrorsWithStringKeys()
    {
        $exception = new PartialDenormalizationException(null, [], ['a' => new ExtraAttributesException(['foo']), 'b' => new ExtraAttributesException(['bar'])]);

        $this->assertSame(['foo', 'bar'], $exception->getExtraAttributesError()->getExtraAttributes());
    }
}
