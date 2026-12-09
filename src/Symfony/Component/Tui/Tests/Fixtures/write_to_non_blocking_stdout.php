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

// The uv event loop driver makes STDOUT non-blocking, as it shares its file description with STDIN
stream_set_blocking(\STDOUT, false);

(new Terminal())->write(str_repeat('x', (int) $argv[1]).'[end]');
