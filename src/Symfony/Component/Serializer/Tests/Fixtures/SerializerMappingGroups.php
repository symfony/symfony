<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Fixtures;

final class SerializerMappingGroups
{
    public const GROUP1 = 'group1';
    public const GROUP2 = 'group2';
    public const READ = [self::GROUP1, self::GROUP2];
}
