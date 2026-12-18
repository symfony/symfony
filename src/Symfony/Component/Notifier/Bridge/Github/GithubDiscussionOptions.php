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

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://docs.github.com/en/graphql/reference/discussions#input-object-creatediscussioninput
 */
final class GithubDiscussionOptions implements MessageOptionsInterface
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
        $options = [
            'repositoryId' => $this->repositoryId,
            'categoryId' => $this->categoryId,
            'title' => $this->title,
            'body' => $this->body,
            'clientMutationId' => $this->clientMutationId,
        ];

        return array_filter($options, static fn ($value) => null !== $value && '' !== $value);
    }

    public function getRecipientId(): ?string
    {
        return $this->repositoryId;
    }

    public function repositoryId(string $repositoryId): static
    {
        $this->repositoryId = $repositoryId;

        return $this;
    }

    public function categoryId(string $categoryId): static
    {
        $this->categoryId = $categoryId;

        return $this;
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function body(string $body): static
    {
        $this->body = $body;

        return $this;
    }

    public function clientMutationId(?string $clientMutationId): static
    {
        $this->clientMutationId = $clientMutationId;

        return $this;
    }
}
