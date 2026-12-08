<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Fixtures;

class FloatRangeDummy
{
    /**
     * @var float<0.0, 1.0>
     */
    public $a;

    /**
     * @var float<min, 100.0>|null
     */
    public $b;

    /**
     * @var float<0.5, max>
     */
    public $c;

    /**
     * @var list<float<0.0, 1.0>>
     */
    public $d;

    /**
     * @var non-negative-float
     */
    public $e;

    /**
     * @var finite-float|null
     */
    public $f;
}
