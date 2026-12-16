<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\LoggerChat;

use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class LoggerChatTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        private ?LoggerInterface $logger = null,
        ?EventDispatcherInterface $dispatcher = null,
        ?HttpClientInterface $client = null,
    ) {
        parent::__construct($dispatcher, $client);
    }

    public function create(Dsn $dsn): LoggerChatTransport
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'logger', $this->getSupportedSchemes());
        }

        if (null === $this->logger) {
            throw new LogicException(\sprintf('Cannot create a transport for scheme "logger" without providing an implementation of "%s".', LoggerInterface::class));
        }

        return new LoggerChatTransport($this->logger, $this->client, $this->dispatcher);
    }

    protected function getSupportedSchemes(): array
    {
        return ['logger'];
    }
}
