<?php

if ('cli-server' !== \PHP_SAPI) {
    // safe guard against unwanted execution
    throw new \Exception("You cannot run this script directly, it's a fixture for TestHttpServer.");
}

switch (parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH)) {
    default:
        exit;

    case '/content-encoding':
        header('Content-Encoding: '.$_SERVER['QUERY_STRING']);
        echo gzencode('foo');
        exit;

    case '/tiny-chunks':
        header('Transfer-Encoding: chunked');
        echo str_repeat("1\r\nx\r\n", 100000)."0\r\n\r\n";
        exit;

    case '/members':
        header('Content-Encoding: gzip');
        echo gzencode('first ').gzencode('second ');
        exit;

    case '/split-members':
        header('Content-Encoding: gzip');
        echo gzencode('first ').substr($member = gzencode('second '), 0, 12);
        flush();
        usleep(100000);
        echo substr($member, 12);
        flush();
        usleep(100000);
        echo str_repeat("\0", 8);
        exit;

    case '/matrix-error':
        http_response_code(500);
        // no break

    case '/matrix':
        // 4 MB of JSON, which gzip shrinks by about 600 times
        $body = json_encode(array_fill(0, 1500, array_fill(0, 1500, 0)));
        break;
}

header('Content-Type: application/json');
header('Content-Encoding: gzip');
echo gzencode($body);
