<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GoSms;

use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Roman Ondráček <mail@romanondracek.cz>
 */
final class GoSmsTransportFactory extends AbstractTransportFactory
{
    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?HttpClientInterface $client = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        parent::__construct($dispatcher, $client);
    }

    public function create(Dsn $dsn): GoSmsTransport
    {
        if ('gosms' !== $dsn->getScheme()) {
            throw new UnsupportedSchemeException($dsn, 'gosms', $this->getSupportedSchemes());
        }

        $channel = filter_var($dsn->getRequiredOption('channel'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1], 'flags' => \FILTER_NULL_ON_FAILURE])
            ?? throw new InvalidArgumentException('The "channel" option must be the numeric ID of a GoSMS channel.');

        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return (new GoSmsTransport($this->getUser($dsn), $this->getPassword($dsn), $channel, $this->client, $this->dispatcher, $this->cache))
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return ['gosms'];
    }
}
