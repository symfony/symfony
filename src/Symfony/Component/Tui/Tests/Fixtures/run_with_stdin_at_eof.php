<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TextWidget;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

// Deprecations of the dependencies are not what the parent process looks for
error_reporting(\E_ALL & ~\E_DEPRECATED);
ini_set('display_errors', 'stderr');

$tui = new Tui();
$tui->add(new TextWidget('Hello'));

echo "[run]\n";
flush();

$tui->run();

echo '[run returned]';
