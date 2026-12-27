<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify;

use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 */
final class GotifyTransportFactory extends AbstractTransportFactory
{
    public function create(Dsn $dsn): GotifyTransport
    {
        if ('gotify' !== $dsn->getScheme()) {
            throw new UnsupportedSchemeException($dsn, 'gotify', $this->getSupportedSchemes());
        }

        $token = $this->getUser($dsn);

        return new GotifyTransport($token, $dsn->getPath(), $this->client, $this->dispatcher)->setHost($dsn->getHost())->setPort($dsn->getPort())->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return ['gotify'];
    }
}
