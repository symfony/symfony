<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\MailerChat;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class MailerChatTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        private ?MailerInterface $mailer = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?HttpClientInterface $client = null,
    ) {
        parent::__construct($dispatcher, $client);
    }

    public function create(Dsn $dsn): MailerChatTransport
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'mailer', $this->getSupportedSchemes());
        }

        if (null === $this->mailer) {
            throw new LogicException(\sprintf('Cannot create a transport for scheme "mailer" without providing an implementation of "%s".', MailerInterface::class));
        }

        $to = $dsn->getRequiredOption('to');
        $from = $dsn->getRequiredOption('from');

        return (new MailerChatTransport($this->mailer, $to, $from, $this->client, $this->dispatcher))->setHost($dsn->getHost());
    }

    protected function getSupportedSchemes(): array
    {
        return ['mailer'];
    }
}
