<?php

return \Symfony\Component\VarExporter\Internal\Hydrator::hydrate(
    $o = [
        clone (($p = &\Symfony\Component\VarExporter\Internal\Registry::$prototypes)['DatePeriod'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('DatePeriod')),
        clone ($p['DateTimeImmutable'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('DateTimeImmutable')),
        clone ($p['DateInterval'] ?? \Symfony\Component\VarExporter\Internal\Registry::p('DateInterval')),
    ],
    null,
    [],
    $o[0],
    [
        -1 => [
            'date' => '2009-10-11 00:00:00.000000',
            'timezone_type' => 3,
            'timezone' => 'Europe/Paris',
        ],
        -2 => [
            'y' => 0,
            'm' => 0,
            'd' => 1,
            'h' => 0,
            'i' => 0,
            's' => 0,
            'f' => 0.0,
            'invert' => 0,
            'days' => false,
            'from_string' => false,
        ],
        [
            'start' => $o[1],
            'current' => null,
            'end' => null,
            'interval' => $o[2],
            'recurrences' => 5,
            'include_start_date' => true,
            'include_end_date' => false,
        ],
    ]
);
