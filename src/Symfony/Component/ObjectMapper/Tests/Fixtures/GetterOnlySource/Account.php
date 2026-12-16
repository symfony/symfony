<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource;

class Account
{
    public function __construct(
        public readonly int $id = 0,
        public string $name = '',
        private string $reference = '',
    ) {
    }

    public static function create(): self
    {
        return new self(42, '', 'ACC-42');
    }

    public function getReference(): string
    {
        return $this->reference;
    }
}
