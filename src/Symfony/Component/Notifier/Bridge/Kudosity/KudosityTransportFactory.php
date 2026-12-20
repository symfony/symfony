<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Kudosity;

use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author Tony Becker <tony.becker@kudosity.com>
 */
final class KudosityTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): KudosityTransport
    {
        $scheme = $dsn->getScheme();

        if ('kudosity' !== $scheme) {
            throw new UnsupportedSchemeException($dsn, 'kudosity', $this->getSupportedSchemes());
        }

        $apiKey = $this->getUser($dsn);
        $from = $dsn->getRequiredOption('from');
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return (new KudosityTransport($apiKey, $from, $this->client, $this->dispatcher))
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return ['kudosity'];
    }
}
