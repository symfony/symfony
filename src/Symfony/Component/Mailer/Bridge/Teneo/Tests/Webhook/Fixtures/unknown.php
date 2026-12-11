<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\RemoteEvent\RemoteEvent;

$events = json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true)['events'];

return [new RemoteEvent('message.deferred', 'evt_01JDK8Z7Q4M9A1B2C3D4E5F6GF', $events[0])];
