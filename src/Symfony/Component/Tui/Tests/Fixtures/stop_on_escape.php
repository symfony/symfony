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
$terminal->start(static function (string $data) use ($terminal): void {
    if ("\x1b" !== $data) {
        return;
    }

    $terminal->stop();

    // Runs once the timer that emitted the Escape key returned
    EventLoop::defer(static function (): void {
        echo EventLoop::getIdentifiers() ? '[callbacks left]' : '[no callback left]';
    });
}, static function (): void {}, static function (): void {});

EventLoop::run();
