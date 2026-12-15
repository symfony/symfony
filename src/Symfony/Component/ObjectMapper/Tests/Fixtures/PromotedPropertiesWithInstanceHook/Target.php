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

class Target
{
    public string $email = '';

    public function __construct(
        public readonly string $id,
        public string $name = '',
        public string $role = '',
    ) {
    }

    public static function create(): self
    {
        return new self('factory-id', 'factory-name', 'factory-role');
    }
}
