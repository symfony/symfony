--TEST--
Test handling an error that happens when all the memory is used
--INI--
display_errors=0
log_errors=0
memory_limit=32M
--FILE--
<?php

use Symfony\Component\ErrorHandler\ErrorHandler;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

ErrorHandler::register()->setExceptionHandler(static function (\Throwable $e): void {
    $page = str_repeat('x', 5 * 1024 * 1024);

    echo $e::class, "\n", $e->getMessage(), "\n";
});

$objects = [];
while (true) {
    $objects[] = new \ArrayObject();
}

?>
--EXPECTF--
Symfony\Component\ErrorHandler\Error\OutOfMemoryError
Error: Allowed memory size of 33554432 bytes exhausted (tried to allocate %d bytes)
