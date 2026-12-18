<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken;

/**
 * An opaque access token and its expiration, when known.
 */
final class AccessToken
{
    private readonly \SensitiveParameterValue $value;

    public function __construct(
        #[\SensitiveParameter] string $value,
        public readonly ?\DateTimeImmutable $expiresAt = null,
    ) {
        if ('' === $value) {
            throw new \InvalidArgumentException('An access token must not be empty.');
        }

        $this->value = new \SensitiveParameterValue($value);
    }

    public function getValue(): string
    {
        return $this->value->getValue();
    }
}
