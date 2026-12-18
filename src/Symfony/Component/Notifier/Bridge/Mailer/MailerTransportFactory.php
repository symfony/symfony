<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Mailer;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @author James Hemery <james@yieldstudio.fr>
 * @author Oskar Stark <oskarstark@googlemail.com>
 * @author Antoine Makdessi <amakdessi@me.com>
 */
final class MailerTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        private ?MailerInterface $mailer = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($dispatcher);
    }

    public function create(Dsn $dsn): MailerTransport
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'mailer', $this->getSupportedSchemes());
        }

        if (null === $this->mailer) {
            throw new LogicException(\sprintf('Cannot create a transport for scheme "mailer" without providing an implementation of "%s".', MailerInterface::class));
        }

        $to = $dsn->getRequiredOption('to');
        $from = $dsn->getRequiredOption('from');

        return (new MailerTransport($this->mailer, $to, $from, $this->dispatcher))->setHost($dsn->getHost());
    }

    protected function getSupportedSchemes(): array
    {
        return ['mailer'];
    }
}
