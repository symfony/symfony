<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\FarazSms;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @see https://docs.farazsms.com
 */
final class FarazSmsOptions implements MessageOptionsInterface
{
    public function __construct(
        private array $options = [],
    ) {
    }

    public function getRecipientId(): ?string
    {
        return null;
    }

    /**
     * @return $this
     */
    public function patternCode(string $patternCode): static
    {
        $this->options['code'] = $patternCode;

        return $this;
    }

    /**
     * @param array<string, string> $attributes
     *
     * @return $this
     */
    public function attributes(array $attributes): static
    {
        $this->options['attributes'] = $attributes;

        return $this;
    }

    public function toArray(): array
    {
        return $this->options;
    }
}
