--TEST--
Test that the memory limit is kept when another shutdown function already raised it
--INI--
display_errors=0
log_errors=0
memory_limit=32M
--FILE--
<?php

use Symfony\Component\ErrorHandler\ErrorHandler;

register_shutdown_function(static function () {
    ini_set('memory_limit', '64M');
});

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

ErrorHandler::register()->setExceptionHandler(static function (\Throwable $e): void {
    echo $e::class, "\n", ini_get('memory_limit'), "\n";
});

$objects = [];
while (true) {
    $objects[] = new \ArrayObject();
}

?>
--EXPECTF--
Symfony\Component\ErrorHandler\Error\OutOfMemoryError
64M
