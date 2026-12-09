<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\HttpCache;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\HttpCache\AbstractSurrogate;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;

class AbstractSurrogateTest extends TestCase
{
    public function testBodyEvalBoundaryIsNotDerivedFromThePreviousOne()
    {
        $generate = \Closure::bind(static function () {
            return self::generateBodyEvalBoundary();
        }, null, AbstractSurrogate::class);

        $first = $generate();
        $second = $generate();

        $this->assertSame(HttpCache::BODY_EVAL_BOUNDARY_LENGTH, \strlen($second));
        $this->assertNotSame($first, $second);

        foreach (array_intersect(['md5', 'xxh128'], hash_algos()) as $algo) {
            $this->assertNotSame(base64_encode(hash($algo, base64_decode($first), true)), $second);
        }
    }
}
