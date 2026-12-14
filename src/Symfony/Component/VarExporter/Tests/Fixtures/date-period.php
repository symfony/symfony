<?php

return \deepclone_from_array([
    'classes' => ['DatePeriod', 'DateTimeImmutable', 'DateInterval'],
    'objectMeta' => [
        [0, -3],
        [1, -1],
        [2, -2],
    ],
    'prepared' => 0,
    'states' => [
        1 => [
            1,
            ['date' => '2009-10-11 00:00:00.000000', 'timezone_type' => 3, 'timezone' => 'Europe/Paris'],
        ],
        [
            2,
            ['y' => 0, 'm' => 0, 'd' => 1, 'h' => 0, 'i' => 0, 's' => 0, 'f' => 0.0, 'invert' => 0, 'days' => false, 'from_string' => false],
        ],
        [
            0,
            ['start' => 1, 'current' => null, 'end' => null, 'interval' => 2, 'recurrences' => 5, 'include_start_date' => true, 'include_end_date' => false],
            ['start' => true, 'interval' => true],
        ],
    ],
], null, true);
