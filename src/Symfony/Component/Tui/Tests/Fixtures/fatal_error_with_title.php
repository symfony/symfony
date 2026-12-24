<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Revolt\EventLoop;
use Symfony\Component\Tui\Terminal\Terminal;
use Symfony\Component\Tui\Tui;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$tui = new Tui(null, $terminal = new Terminal());

EventLoop::queue(static function () use ($terminal): void {
    $terminal->setTitle('App');
    ini_set('display_errors', '1');
    ini_set('memory_limit', '64M');
    echo '[fatal]';
    str_repeat('x', 128 * 1024 * 1024);
});

$tui->run();
