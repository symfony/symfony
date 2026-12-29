<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Listens on all the IPv4 addresses and keeps the connections open. Replies with the IP that the client connected to, the number of the connection and the request line.
// Redirects requests for "/?location=<url>".

$server = stream_socket_server('tcp://0.0.0.0:0');
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
$connections = [];
$count = 0;

while (true) {
    $read = [$server, ...$connections];
    $write = $except = null;

    if (!stream_select($read, $write, $except, 30)) {
        exit(1);
    }

    foreach ($read as $stream) {
        if ($server === $stream) {
            $connections[++$count] = stream_socket_accept($server);
            continue;
        }

        $number = array_search($stream, $connections, true);

        if (false === $requestLine = fgets($stream)) {
            fclose($stream);
            unset($connections[$number]);
            continue;
        }

        while (!in_array(fgets($stream), ["\r\n", false], true)) {
        }

        if (2 === count($location = explode('/?location=', explode(' ', $requestLine)[1]))) {
            fwrite($stream, "HTTP/1.1 302 Found\r\nLocation: $location[1]\r\nContent-Length: 0\r\n\r\n");
            continue;
        }

        $body = json_encode([strstr(stream_socket_get_name($stream, false), ':', true), $number, trim($requestLine)]);
        fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
    }
}
