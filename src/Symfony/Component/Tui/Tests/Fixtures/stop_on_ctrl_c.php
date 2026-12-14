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
    if ("\x1b[99;5u" === $data) {
        $terminal->stop();
    }
}, static function (): void {}, static function (): void {});

EventLoop::run();

echo '[stopped]';

// What a shell would read next, as it reads the file descriptor and not what PHP buffered
echo stream_get_contents(fopen('php://stdin', 'r'));
