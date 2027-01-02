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
use Symfony\Component\Tui\Tui;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$tui = new Tui();

EventLoop::queue(static function () use ($tui): void {
    $tui->suspend(static function (): void {
        // Like the terminal, which sends the signal to PHP and to the program
        posix_kill(getmypid(), \SIGINT);
        $process = proc_open(['sh', '-c', 'kill -INT $$; sleep 5'], [], $pipes);
        while (($status = proc_get_status($process))['running']) {
            usleep(1000);
        }
        echo '[program ended by '.$status['termsig'].'][suspended]';
    });
    EventLoop::delay(0.02, static function (): void {
        echo '[resumed]';
        posix_kill(getmypid(), \SIGINT);
        usleep(1000);
        echo '[still running]';
    });
});

$tui->run();
