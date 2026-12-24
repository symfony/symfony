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
foreach (array_slice($argv, 1) as $step) {
    match ($step) {
        'start' => $terminal->start(static function (): void {}, static function (): void {}, static function (): void {}),
        'stop' => $terminal->stop(),
        default => $terminal->setTitle($step),
    };
}
