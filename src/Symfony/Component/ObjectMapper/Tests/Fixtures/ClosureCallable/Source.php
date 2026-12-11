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

#[Map(Target::class, null, static function (): bool {
    return true;
}, static function (object $target): object {
    return $target;
})]
class Source
{
    #[Map(null, null, null, static function (string $value): string {
        return strtoupper($value);
    })]
    public string $name = 'alice';

    #[Map(null, null, static function (?string $value): bool {
        return null !== $value;
    })]
    public ?string $nickname = null;
}
