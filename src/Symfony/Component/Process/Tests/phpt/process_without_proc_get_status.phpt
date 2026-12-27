--TEST--
Process throws a LogicException when proc_get_status() is disabled
--INI--
disable_functions=proc_get_status
opcache.enable=0
--FILE--
<?php

use Symfony\Component\Process\Exception\LogicException;
use Symfony\Component\Process\Process;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

try {
    (new Process(['echo', 'hello']))->run();
} catch (LogicException $e) {
    echo $e->getMessage(), "\n";
}
?>
--EXPECT--
The Process class relies on "proc_get_status", which is not available on your PHP installation.
