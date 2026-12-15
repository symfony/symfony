<?php

use Symfony\Component\HttpFoundation\HeaderUtils;

require dirname(__DIR__, 2).'/HeaderUtils.php';

$query = hex2bin($argv[1]);
parse_str($query, $expected);

echo serialize([$expected, HeaderUtils::parseQuery($query)]);
