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

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$terminal = new Terminal();
$terminal->start(static function (): void {}, static function (): void {}, static function (): void {});

// Give the loop a few turns, so that STDIN has been polled at least once whatever the driver
$turns = 5;
$report = static function () use (&$report, &$turns, $terminal): void {
    if (--$turns > 0) {
        EventLoop::defer($report);

        return;
    }

    echo EventLoop::getIdentifiers() ? '[kept alive]' : '[nothing kept alive]';

    $terminal->stop();

    echo EventLoop::getIdentifiers() ? '[callbacks left]' : '[no callback left]';
    exit(0);
};

EventLoop::defer($report);
EventLoop::run();
