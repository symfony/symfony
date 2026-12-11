<?php

return \Symfony\Component\VarExporter\Internal\Hydrator::hydrate(
    $o = [
        clone (($p = &\Symfony\Component\VarExporter\Internal\Registry::$prototypes)['ArrayObject'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('ArrayObject')),
        clone ($p['stdClass'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('stdClass')),
        clone ($p['DateTimeImmutable'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('DateTimeImmutable')),
    ],
    null,
    [],
    $o[0],
    [
        -2 => [
            'date' => '2009-10-11 00:00:00.000000',
            'timezone_type' => 3,
            'timezone' => 'Europe/Paris',
        ],
        0 => [
            0,
            [
                $o[1],
                $o[2],
            ],
            [],
            null,
        ],
    ]
);
