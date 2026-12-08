<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Replies to one request with the bytes read on STDIN, then closes the connection after the number of seconds given as first argument.

$reply = stream_get_contents(\STDIN);
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false);

if (!$connection = stream_socket_accept($server, 10)) {
    exit(1);
}

$request = '';
while (!str_ends_with($request, "\r\n\r\n") && false !== $line = fgets($connection)) {
    $request .= $line;
}

// read the whole request first, so that closing does not reset the connection
if (preg_match('/^Content-Length: (\d+)\r$/mi', $request, $m)) {
    stream_get_contents($connection, (int) $m[1]);
}

fwrite($connection, $reply);
sleep((int) ($argv[1] ?? 0));
fclose($connection);
