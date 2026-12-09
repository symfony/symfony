<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 */
final class JiraTransportFactory extends AbstractTransportFactory
{
    private const string SUPPORTED_SCHEME = 'jira';

    public function __construct(
        ?EventDispatcherInterface $dispatcher = null,
        ?HttpClientInterface $client = null,
        private ?LoggerInterface $logger = null,
    ) {
        parent::__construct($dispatcher, $client);
    }

    public function create(Dsn $dsn): JiraTransport
    {
        $scheme = $dsn->getScheme();

        if (self::SUPPORTED_SCHEME !== $scheme) {
            throw new UnsupportedSchemeException($dsn, self::SUPPORTED_SCHEME, $this->getSupportedSchemes());
        }

        $cloudId = $this->getUser($dsn);
        $token = $this->getPassword($dsn);
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        $apiVersion = $dsn->getRequiredOption('api_version');
        $projectId = $dsn->getOption('project_id');
        $projectKey = $dsn->getOption('project_key');
        $issueTypeId = $dsn->getOption('issue_type_id');
        $issueTypeName = $dsn->getOption('issue_type_name');

        return new JiraTransport(
            $cloudId,
            $token,
            $this->logger ?? new NullLogger(),
            $apiVersion,
            $projectId,
            $projectKey,
            $issueTypeId,
            $issueTypeName,
            $this->client,
            $this->dispatcher,
        )
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SUPPORTED_SCHEME];
    }
}
