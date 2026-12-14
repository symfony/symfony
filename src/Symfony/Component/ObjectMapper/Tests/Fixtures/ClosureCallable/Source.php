<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\ClosureCallable;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Target::class, if: static function (): bool {
    return true;
}, transform: static function (object $target): object {
    return $target;
})]
class Source
{
    #[Map(transform: static function (string $value): string {
        return strtoupper($value);
    })]
    public string $name = 'alice';

    #[Map(if: static function (?string $value): bool {
        return null !== $value;
    })]
    public ?string $nickname = null;
}
