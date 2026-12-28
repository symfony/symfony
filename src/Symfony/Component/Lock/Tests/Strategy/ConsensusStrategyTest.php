<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests\Strategy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Strategy\ConsensusStrategy;

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class ConsensusStrategyTest extends TestCase
{
    private ConsensusStrategy $strategy;

    protected function setUp(): void
    {
        $this->strategy = new ConsensusStrategy();
    }

    public static function provideMetResults(): iterable
    {
        yield [1, 1, true];
        yield [0, 1, false];

        yield [2, 2, true];
        yield [1, 2, false];
        yield [0, 2, false];

        yield [3, 3, true];
        yield [2, 3, true];
        yield [1, 3, false];
        yield [0, 3, false];

        yield [3, 4, true];
        yield [2, 4, false];
    }

    public static function provideCanBeMetResults(): iterable
    {
        yield [0, 1, true];
        yield [1, 1, false];

        yield [0, 2, true];
        yield [1, 2, false];
        yield [2, 2, false];

        yield [0, 3, true];
        yield [1, 3, true];
        yield [2, 3, false];
        yield [3, 3, false];

        yield [1, 4, true];
        yield [2, 4, false];
    }

    #[DataProvider('provideMetResults')]
    public function testMet(int $success, int $total, bool $isMet)
    {
        $this->assertSame($isMet, $this->strategy->isMet($success, $total));
    }

    #[DataProvider('provideCanBeMetResults')]
    public function testCanBeMet(int $failure, int $total, bool $canBeMet)
    {
        $this->assertSame($canBeMet, $this->strategy->canBeMet($failure, $total));
    }
}
