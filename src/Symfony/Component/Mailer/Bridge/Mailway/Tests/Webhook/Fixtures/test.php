<?php

use Symfony\Component\RemoteEvent\RemoteEvent;

return [new RemoteEvent('webhook.test', 'we.01kx0q8d2e3f4g5h6j7k8m9n0y', json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true))];
