<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Logger;

use Psr\Log\LoggerInterface;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @author James Hemery <james@yieldstudio.fr>
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class LoggerTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        private ?LoggerInterface $logger = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($dispatcher);
    }

    public function create(Dsn $dsn): LoggerTransport
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'logger', $this->getSupportedSchemes());
        }

        if (null === $this->logger) {
            throw new LogicException(\sprintf('Cannot create a transport for scheme "logger" without providing an implementation of "%s".', LoggerInterface::class));
        }

        return new LoggerTransport($this->logger, $this->dispatcher);
    }

    protected function getSupportedSchemes(): array
    {
        return ['logger'];
    }
}
