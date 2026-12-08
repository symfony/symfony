<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Trello;

use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author https://github.com/kevinonthebit
 */
final class TrelloTransportFactory extends AbstractTransportFactory
{
    private const string SUPPORTED_SCHEME = 'trello';

    public function create(Dsn $dsn): TrelloTransport
    {
        $scheme = $dsn->getScheme();

        if (self::SUPPORTED_SCHEME !== $scheme) {
            throw new UnsupportedSchemeException($dsn, self::SUPPORTED_SCHEME, $this->getSupportedSchemes());
        }

        $apiKey = $this->getUser($dsn);
        $token = $this->getPassword($dsn);
        $idList = $dsn->getOption('id_list');
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return new TrelloTransport($apiKey, $token, $idList, $this->client, $this->dispatcher)
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SUPPORTED_SCHEME];
    }
}
