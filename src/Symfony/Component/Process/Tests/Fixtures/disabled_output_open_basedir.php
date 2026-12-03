<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Symfony\\Component\\Process\\')) {
        require dirname(__DIR__, 2).'/'.strtr(substr($class, 26), '\\', '/').'.php';
    }
});

use Symfony\Component\Process\Process;

$process = new Process([\PHP_BINARY, '-r', 'echo "output";'], __DIR__);
$process->disableOutput();

echo $process->run();
