<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency;

/**
 * @experimental
 */
final readonly class IdempotencyKey
{
    public string $id;

    public function __construct(#[\SensitiveParameter] string $scope, #[\SensitiveParameter] string $value)
    {
        if ('' === $scope || '' === $value || \strlen($scope) > 255 || \strlen($value) > 255) {
            throw new \InvalidArgumentException('The scope and key must each contain between 1 and 255 bytes.');
        }

        $this->id = hash('sha256', \strlen($scope).':'.$scope.$value);
    }
}
