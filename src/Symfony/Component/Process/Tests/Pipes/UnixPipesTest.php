<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Process\Tests\Pipes;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Pipes\UnixPipes;

class UnixPipesTest extends TestCase
{
    public function testReadIsBoundedWhenMoreDataKeepsArriving()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Unix pipes are not used on Windows');
        }

        // A file stays readable until its end, like a pipe that the process refills as fast as it is read
        $stream = tmpfile();
        fwrite($stream, str_repeat('a', 3 * 1048576));
        rewind($stream);

        $pipes = new UnixPipes(false, false, null, true);
        $pipes->pipes = [1 => $stream];

        $pieces = [];
        while ($pipes->areOpen()) {
            foreach ($pipes->readAndWrite(false, true) as $data) {
                $pieces[] = \strlen($data);
            }
        }

        $this->assertSame(3 * 1048576, array_sum($pieces));
        $this->assertLessThanOrEqual(1048576, max($pieces));
    }
}
