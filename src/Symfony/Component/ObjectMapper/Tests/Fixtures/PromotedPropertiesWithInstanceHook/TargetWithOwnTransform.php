<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: PlainSource::class, transform: [self::class, 'create'])]
class TargetWithOwnTransform
{
    public string $email = '';

    public function __construct(
        public string $name = '',
    ) {
    }

    public static function create(): self
    {
        return new self('guest');
    }
}
