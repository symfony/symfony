<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Wayvz;

use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author WAYVZ <hfares@wayvzgroup.com>
 */
final class WayvzTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): WayvzTransport
    {
        $scheme = $dsn->getScheme();

        if ('wayvz' !== $scheme) {
            throw new UnsupportedSchemeException($dsn, 'wayvz', $this->getSupportedSchemes());
        }

        $apiKey = $this->getUser($dsn);
        $from = $dsn->getRequiredOption('from');
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();
        $port = $dsn->getPort();

        return (new WayvzTransport($apiKey, $from, $this->client, $this->dispatcher))->setHost($host)->setPort($port)->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return ['wayvz'];
    }
}
