<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Process;

/**
 * Simulates a system clock that is changed by $GLOBALS['system_clock_step'] seconds each time it is read.
 */
function microtime(bool $as_float = false): float
{
    static $offset = 0;

    return \microtime(true) + ($offset += $GLOBALS['system_clock_step']);
}
