<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Tui\Terminal\ColorMode;
use Symfony\Component\Tui\Terminal\Terminal;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

if (isset($argv[1])) {
    Terminal::setColorMode(constant(ColorMode::class.'::'.$argv[1]));
}

(new Terminal())->write("\x1b[1;38;2;255;136;0mx\x1b[0m");
