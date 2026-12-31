<?php

use Symfony\Component\HttpFoundation\HeaderUtils;

require dirname(__DIR__, 2).'/HeaderUtils.php';

$query = hex2bin($argv[1]);
if (isset($argv[2])) {
    echo serialize(HeaderUtils::parseQuery($query, false, hex2bin($argv[2])));

    return;
}

parse_str($query, $expected);

echo serialize([$expected, HeaderUtils::parseQuery($query)]);
