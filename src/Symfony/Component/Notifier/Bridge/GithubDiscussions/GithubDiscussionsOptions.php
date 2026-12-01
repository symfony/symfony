<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GithubDiscussions;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://docs.github.com/en/graphql/reference/discussions#input-object-creatediscussioninput
 */
class GithubDiscussionsOptions implements MessageOptionsInterface
{
    /**
     * @var string|null Repository node id (GraphQL "ID!" type)
     */
    private ?string $repositoryId = null;
    /**
     * @var string|null Discussion category node id (GraphQL "ID!" type)
     */
    private ?string $categoryId = null;
    /**
     * @var string|null Discussion title (GraphQL "String!" type)
     */
    private ?string $title = null;
    /**
     * @var string|null Discussion body (GraphQL "String!" type)
     */
    private ?string $body = null;
    /**
     * @var string|null Client mutation unique identifier (GraphQL "String" type)
     */
    private ?string $clientMutationId = null;

    public function toArray(): array
    {
        return [
            'repositoryId' => $this->repositoryId,
            'categoryId' => $this->categoryId,
            'title' => $this->title,
            'body' => $this->body,
            'clientMutationId' => $this->clientMutationId,
        ];
    }

    public function getRecipientId(): ?string
    {
        return $this->repositoryId;
    }

    public function setRepositoryId(string $repositoryId): static
    {
        $this->repositoryId = $repositoryId;

        return $this;
    }

    public function setCategoryId(string $categoryId): static
    {
        $this->categoryId = $categoryId;

        return $this;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function setBody(string $body): static
    {
        $this->body = $body;

        return $this;
    }

    public function setClientMutationId(?string $clientMutationId): static
    {
        $this->clientMutationId = $clientMutationId;

        return $this;
    }
}
