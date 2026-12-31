<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\SerializerMappingGroups;
use Symfony\Component\Serializer\Tests\Fixtures\SerializerMappingLoadCounter;

++SerializerMappingLoadCounter::$count;

return [
    GroupDummy::class => [
        'attributes' => [
            'foo' => [
                'groups' => [SerializerMappingGroups::GROUP1],
            ],
        ],
    ],
];
