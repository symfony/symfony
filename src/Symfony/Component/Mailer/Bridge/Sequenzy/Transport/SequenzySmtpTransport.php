<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sequenzy\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Relays through the Sequenzy SMTP server.
 *
 * @see https://docs.sequenzy.com/send-email/smtp
 *
 * @author Nicolay <nikpolale@gmail.com>
 */
final class SequenzySmtpTransport extends EsmtpTransport
{
    /**
     * Without a port, implicit TLS uses port 465 and STARTTLS port 587, as documented by Sequenzy.
     *
     * A port of your own replaces that. When $tls is null, the port decides: 465 uses implicit TLS and every other port uses STARTTLS.
     */
    public function __construct(#[\SensitiveParameter] string $apiKey, ?string $host = null, ?int $port = null, ?bool $tls = null, ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null)
    {
        parent::__construct($host ?? 'smtp.sequenzy.com', $port ?? (true === $tls ? 465 : 587), $tls, $dispatcher, $logger);

        $this->setRequireTls(true);
        $this->setUsername('api');
        $this->setPassword($apiKey);
    }
}
