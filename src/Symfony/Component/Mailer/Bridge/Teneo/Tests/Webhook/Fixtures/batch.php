<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

$batch = [];

foreach (['delivered', 'bounced', 'expired', 'dropped', 'complained', 'test', 'unknown'] as $name) {
    $events = include __DIR__.'/'.$name.'.php';
    array_push($batch, ...$events);
}

return $batch;
