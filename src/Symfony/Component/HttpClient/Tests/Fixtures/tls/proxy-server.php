<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// A proxy that requires the credentials "user:pass" for CONNECT requests, then
// plays the origin itself: it answers the tunneled TLS request with its headers as JSON.

$port = (int) ($argv[1] ?? 8069);
$context = stream_context_create(['ssl' => ['local_cert' => __DIR__.'/server.crt', 'local_pk' => __DIR__.'/server.key']]);
$server = stream_socket_server('tcp://127.0.0.1:'.$port, $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);

$readHeaders = static function ($conn): array {
    $headers = [];
    while (false !== ($line = fgets($conn)) && '' !== ($line = trim($line))) {
        if (false !== $i = strpos($line, ':')) {
            $headers[strtolower(substr($line, 0, $i))] = trim(substr($line, $i + 1));
        }
    }

    return $headers;
};

while (true) {
    if (!$conn = @stream_socket_accept($server, 30)) {
        continue;
    }

    $method = explode(' ', (string) fgets($conn))[0];
    $headers = $readHeaders($conn);

    if ('CONNECT' !== $method || 'Basic '.base64_encode('user:pass') !== ($headers['proxy-authorization'] ?? null)) {
        fwrite($conn, "HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($conn);
        continue;
    }

    fwrite($conn, "HTTP/1.1 200 Connection established\r\n\r\n");

    if (@stream_socket_enable_crypto($conn, true, \STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fgets($conn);
        $body = json_encode($readHeaders($conn));
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    }

    fclose($conn);
}
