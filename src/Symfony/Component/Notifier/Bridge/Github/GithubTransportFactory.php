<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Github;

use Symfony\Component\Notifier\Exception\IncompleteDsnException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://symfony.com/doc/current/mailer.html#custom-transport-factories
 */
final class GithubTransportFactory extends AbstractTransportFactory
{
    private const string SUPPORTED_SCHEME = 'github';

    public function create(Dsn $dsn): GithubDiscussionTransport|GithubIssueTransport
    {
        $scheme = $dsn->getScheme();

        if (self::SUPPORTED_SCHEME !== $scheme) {
            throw new UnsupportedSchemeException($dsn, self::SUPPORTED_SCHEME, $this->getSupportedSchemes());
        }

        $type = $dsn->getOption('type', 'issue');

        return match ($type) {
            'discussion' => $this->createDiscussionTransport($dsn),
            'issue' => $this->createIssueTransport($dsn),
            default => throw new IncompleteDsnException(\sprintf('the "%s" type is not supported. Supported types for notifier "%s" are: "discussion", "issue" (default).', $type, self::SUPPORTED_SCHEME), self::SUPPORTED_SCHEME.'://'.$dsn->getHost()),
        };
    }

    protected function getSupportedSchemes(): array
    {
        return [self::SUPPORTED_SCHEME];
    }

    protected function getUser(Dsn $dsn): string
    {
        return $dsn->getUser() ?? throw new IncompleteDsnException('access token is missing.', self::SUPPORTED_SCHEME.'://'.$dsn->getHost());
    }

    private function createDiscussionTransport(Dsn $dsn): GithubDiscussionTransport
    {
        $accessToken = $this->getUser($dsn);
        $repositoryId = $dsn->getOption('repository_id');
        $categoryId = $dsn->getOption('category_id');
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return new GithubDiscussionTransport($accessToken, $repositoryId, $categoryId, $this->client, $this->dispatcher)
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }

    private function createIssueTransport(Dsn $dsn): GithubIssueTransport
    {
        $accessToken = $this->getUser($dsn);
        $apiVersion = $dsn->getOption('api_version');
        $repository = $dsn->getOption('repository');
        $host = 'default' === $dsn->getHost() ? null : $dsn->getHost();

        return new GithubIssueTransport($accessToken, $apiVersion, $repository, $this->client, $this->dispatcher)
            ->setHost($host)
            ->setPort($dsn->getPort())
            ->setSsl($this->getSsl($dsn));
    }
}
