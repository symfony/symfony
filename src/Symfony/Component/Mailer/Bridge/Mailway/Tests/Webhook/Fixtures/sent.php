<?php

use Symfony\Component\RemoteEvent\RemoteEvent;

return [new RemoteEvent('mail.sent', 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true))];
