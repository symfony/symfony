<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: Source::class)]
class TransformedTarget
{
    public static int $transforms = 0;

    #[Map(source: 'value', transform: [self::class, 'transform'])]
    public string $value = 'default';

    public static function transform(string $value): string
    {
        ++self::$transforms;

        return strtoupper($value);
    }
}
