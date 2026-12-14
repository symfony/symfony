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
(new ReflectionProperty($terminal, 'cachedColumns'))->setValue($terminal, 80);
(new ReflectionProperty($terminal, 'cachedRows'))->setValue($terminal, 24);
echo '[before '.$terminal->getColumns().'x'.$terminal->getRows().']';

$terminal->start(static function (): void {}, static function (): void {}, static function (): void {});
echo '[after '.$terminal->getColumns().'x'.$terminal->getRows().']';
$terminal->stop();
