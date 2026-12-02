<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Transport;

use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * @author Bram Van Daele <bram@teneo.be>
 */
final class TeneoTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): TransportInterface
    {
        $scheme = $dsn->getScheme();

        if ('teneo+https' === $scheme) {
            $user = $this->getUser($dsn);
            $password = $this->getPassword($dsn);
            $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();
            $mailClass = $dsn->getOption('mailclass') ?? (str_contains($user, '@') ? null : $user);

            return (new TeneoHttpTransport($this->getLogin($user), $password, $mailClass, $this->client, $this->dispatcher, $this->logger))->setHost($host)->setPort($dsn->getPort());
        }

        if ('teneo+smtp' === $scheme || 'teneo' === $scheme) {
            $user = $this->getUser($dsn);
            $password = $this->getPassword($dsn);

            return (new TeneoSmtpTransport($this->getLogin($user), $password, $this->dispatcher, $this->logger))->setRequireTls($dsn->getBooleanOption('require_tls', true));
        }

        throw new UnsupportedSchemeException($dsn, 'teneo', $this->getSupportedSchemes());
    }

    protected function getSupportedSchemes(): array
    {
        return ['teneo', 'teneo+smtp', 'teneo+https'];
    }

    /**
     * The user part of the DSN is either the full relay login or only the name of the relay account.
     */
    private function getLogin(string $user): string
    {
        return str_contains($user, '@') ? $user : 'mailclass-'.$user.'@tlsrelay.teneo.be';
    }
}
