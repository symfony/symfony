<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Response;

function time_nanosleep(int $seconds, int $nanoseconds): bool
{
    if (!isset($GLOBALS['recorded_pauses'])) {
        return \time_nanosleep($seconds, $nanoseconds);
    }

    $GLOBALS['recorded_pauses'][] = [$seconds, $nanoseconds];

    return true;
}
