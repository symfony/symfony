<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Serves TLS on two ports: the first one with the key of server.crt, the second one with the key of other-server.crt.
// On the first port, "/redirect" redirects to the second port, and "/drop" closes the connection
// without a response, then the next connection on that port gets the other key.

$port = (int) ($argv[1] ?? 8063);
$otherPort = (int) ($argv[2] ?? 8064);

$pinned = ['local_cert' => __DIR__.'/server.crt', 'local_pk' => __DIR__.'/server.key'];
$other = ['local_cert' => __DIR__.'/other-server.crt', 'local_pk' => __DIR__.'/other-server.key'];

$flags = \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN;
$otherServer = stream_socket_server('tcp://127.0.0.1:'.$otherPort, $errno, $errstr, $flags, stream_context_create(['ssl' => $other]));
$server = stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $errstr, $flags, stream_context_create(['ssl' => $pinned]));
$useOtherKey = false;

while (true) {
    $read = [$server, $otherServer];
    $write = $except = null;

    if (!@stream_select($read, $write, $except, 30)) {
        continue;
    }

    foreach ($read as $socket) {
        if (!$conn = @stream_socket_accept($socket, 0)) {
            continue;
        }

        stream_set_timeout($conn, 5);

        if ("\x16" !== stream_socket_recvfrom($conn, 1, \STREAM_PEEK)) {
            fclose($conn);
            continue;
        }

        if ($hasPinnedKey = $socket === $server && !$useOtherKey) {
            stream_context_set_option($server, ['ssl' => $pinned]);
        } elseif ($socket === $server) {
            stream_context_set_option($server, ['ssl' => $other]);
            $useOtherKey = false;
        }

        if (!@stream_socket_enable_crypto($conn, true, \STREAM_CRYPTO_METHOD_TLS_SERVER)) {
            fclose($conn);
            continue;
        }

        $path = explode(' ', (string) fgets($conn))[1] ?? '/';
        while (false !== ($line = fgets($conn)) && '' !== trim($line)) {
        }

        if ($hasPinnedKey && '/drop' === $path) {
            $useOtherKey = true;
        } elseif ($hasPinnedKey && '/redirect' === $path) {
            fwrite($conn, "HTTP/1.1 307 Temporary Redirect\r\nLocation: https://127.0.0.1:$otherPort/\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        } else {
            fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        }

        fclose($conn);
    }
}
