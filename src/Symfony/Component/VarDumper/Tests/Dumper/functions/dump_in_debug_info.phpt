--TEST--
dump() forwards warnings during and after a nested dump
--INI--
memory_limit=64M
--FILE--
<?php
putenv('NO_COLOR=1');

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

set_error_handler(static function ($type, $message) { echo $message."\n"; });

dump(new class {
    public function __debugInfo(): array
    {
        dump(new class {
            public function __debugInfo(): array
            {
                trigger_error('During nested dump', E_USER_WARNING);

                return [];
            }
        });
        trigger_error('After nested dump', E_USER_WARNING);

        return [];
    }
});

--EXPECTF--
During nested dump
class@anonymous {#%d}
After nested dump
class@anonymous {#%d}
