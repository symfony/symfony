<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Tui\Terminal\Terminal;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$terminal = new Terminal();

stream_set_blocking(\STDOUT, false);
while (0 < fwrite(\STDOUT, str_repeat(' ', 8192))) {
}
fwrite(\STDERR, "[full]\n");

$terminal->write('[written]');
fwrite(\STDERR, "[returned]\n");
