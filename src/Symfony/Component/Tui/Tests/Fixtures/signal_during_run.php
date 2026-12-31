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
use Symfony\Component\Tui\Widget\TextWidget;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$signal = (int) $argv[1];
$case = $argv[2] ?? null;

if ('ignored' === $case) {
    pcntl_signal($signal, \SIG_IGN);
}

$tui = new Tui();
$tui->add(new TextWidget('Hello'));

if ('handled' === $case) {
    // Added once the TUI runs, so that it replaces what the TUI does
    EventLoop::queue(static fn () => EventLoop::onSignal($signal, static function () use ($tui): void {
        echo '[handled]';
        $tui->stop();
    }));
}

if ('chained' === $case) {
    // Like the signal registry of Console, which calls the handler it replaces
    EventLoop::queue(static function () use ($tui, $signal): void {
        $previous = pcntl_signal_get_handler($signal);
        pcntl_signal($signal, static function (int $signal) use ($tui, $previous): void {
            $previous($signal);
            echo '[handled]';
            $tui->stop();
        });
    });
}

EventLoop::delay(0.05, static function () use ($tui, $signal, $case): void {
    if ('fork' === $case) {
        echo '[fork]';
        if (0 === $pid = pcntl_fork()) {
            posix_kill(getmypid(), $signal);
            usleep(1);
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        echo '[child ended by '.(pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 'itself').']';
        $tui->stop();

        return;
    }

    if ('stopped' === $case) {
        $tui->stop();
    }

    echo '[signal]';

    if ('stopped' === $case) {
        echo \SIG_DFL === pcntl_signal_get_handler($signal) ? '[default handler]' : '[other handler]';
    }

    posix_kill(getmypid(), $signal);

    if ('busy' === $case) {
        $end = hrtime(true) + 2e9;
        while (hrtime(true) < $end) {
        }
        echo '[still busy]';
    }

    if ('ignored' === $case) {
        EventLoop::delay(0.05, $tui->stop(...));
    }
});

$tui->run();

echo '[run returned]';
