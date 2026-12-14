<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourcesWithTransform;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: ApiSource::class, transform: [self::class, 'fromApi'])]
#[Map(source: FormSource::class, transform: [self::class, 'fromForm'])]
class Target
{
    public string $name = '';
    public string $origin = '';

    public static function fromApi(mixed $value, object $source, ?object $target): self
    {
        $value->origin = 'api';

        return $value;
    }

    public static function fromForm(mixed $value, object $source, ?object $target): self
    {
        $value->origin = 'form';

        return $value;
    }
}
