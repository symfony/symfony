<?php

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

use Symfony\Component\Console\Output\StreamOutput;

// On a terminal, an event loop that watches STDIN makes STDOUT non-blocking too, as both point to the same file description
stream_set_blocking(\STDOUT, false);

(new StreamOutput(\STDOUT, StreamOutput::VERBOSITY_NORMAL, false))->write(str_repeat('x', (int) $argv[1]).'[end]');
