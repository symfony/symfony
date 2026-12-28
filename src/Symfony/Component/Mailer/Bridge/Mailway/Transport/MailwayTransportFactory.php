<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Transport;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class MailwayTransportFactory extends AbstractTransportFactory
{
    public function create(#[\SensitiveParameter] Dsn $dsn): TransportInterface
    {
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();
        $region = $dsn->getOption('region');
        $sandbox = $dsn->getOption('sandbox', 'false');

        // an invalid value would otherwise send real emails, or send them to another host
        if (null !== $region && (!\is_string($region) || !preg_match('/^[a-z]+$/D', $region))) {
            throw new InvalidArgumentException('The "region" option of a Mailway DSN must be the name of a region, such as "eu".');
        }
        if ((\is_string($sandbox) && '' === trim($sandbox)) || null === $sandbox = filter_var($sandbox, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)) {
            throw new InvalidArgumentException('The "sandbox" option of a Mailway DSN must be "true" or "false".');
        }

        // an explicit host overrides both options, so the emails would silently leave the region or the sandbox
        if ($host && ($region || $sandbox)) {
            throw new InvalidArgumentException('The "region" and "sandbox" options of a Mailway DSN require the "default" host.');
        }

        return match ($dsn->getScheme()) {
            'mailway', 'mailway+https' => (new MailwayHttpTransport($this->getUser($dsn), $this->client, $this->dispatcher, $this->logger, $region, $sandbox))
                ->setHost($host)
                ->setPort($dsn->getPort()),
            'mailway+smtp' => (new MailwaySmtpTransport($this->getUser($dsn), $this->getPassword($dsn), $host, $dsn->getPort(), $this->dispatcher, $this->logger, $region, $sandbox))
                ->setRequireTls($dsn->getBooleanOption('require_tls', true)),
            default => throw new UnsupportedSchemeException($dsn, 'mailway', $this->getSupportedSchemes()),
        };
    }

    protected function getSupportedSchemes(): array
    {
        return ['mailway', 'mailway+https', 'mailway+smtp'];
    }
}
