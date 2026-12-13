<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GoSms;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author Roman Ondráček <mail@romanondracek.cz>
 */
final class GoSmsOptions implements MessageOptionsInterface
{
    public function __construct(
        private array $options = [],
    ) {
    }

    public function toArray(): array
    {
        return $this->options;
    }

    public function getRecipientId(): ?string
    {
        return null;
    }

    /**
     * Sends the message over another channel than the one of the DSN.
     *
     * @return $this
     */
    public function channel(int $channel): static
    {
        $this->options['channel'] = $channel;

        return $this;
    }

    /**
     * Delays sending the message to the given time.
     *
     * @return $this
     */
    public function expectedSendStart(\DateTimeInterface $expectedSendStart): static
    {
        $this->options['expectedSendStart'] = \DateTimeImmutable::createFromInterface($expectedSendStart)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');

        return $this;
    }
}
