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
 * @see https://docs.github.com/en/rest/issues/issues?apiVersion=2026-03-10#create-an-issue
 */
final class GithubIssueOptions implements MessageOptionsInterface
{
    private ?string $repository = null;
    private ?string $title = null;
    private ?string $body = null;
    private ?string $status = null;
    private string|int|null $milestone = null;
    private ?array $labels = null;
    private ?array $assignees = null;
    private ?array $issueFieldValues = null;
    private ?string $type = null;
    private ?int $parentIssueId = null;

    public function toArray(): array
    {
        $options = [
            'title' => $this->title,
            'body' => $this->body,
            'status' => $this->status,
            'milestone' => $this->milestone,
            'labels' => $this->labels,
            'assignees' => $this->assignees,
            'issue_field_values' => $this->issueFieldValues,
            'type' => $this->type,
            'parent_issue_id' => $this->parentIssueId,
        ];

        return array_filter($options, static fn ($value) => null !== $value && '' !== $value);
    }

    public function getRecipientId(): ?string
    {
        return $this->repository;
    }

    public function repository(string $repository): static
    {
        $this->repository = $repository;

        return $this;
    }

    public function title(string|int $title): static
    {
        $this->title = (string) $title;

        return $this;
    }

    public function body(string $body): static
    {
        $this->body = $body;

        return $this;
    }

    public function status(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function milestone(string|int|null $milestone): static
    {
        $this->milestone = $milestone;

        return $this;
    }

    /**
     * @param array<string> $labels
     */
    public function labels(array $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    /**
     * @param array<string> $assignees
     */
    public function assignees(array $assignees): static
    {
        $this->assignees = $assignees;

        return $this;
    }

    /**
     * @param array<array{field_id: int, value: string|int|array}> $issueFieldValues
     */
    public function issueFieldValues(array $issueFieldValues): static
    {
        $this->issueFieldValues = $issueFieldValues;

        return $this;
    }

    public function type(?string $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function parentIssueId(int $parentIssueId): static
    {
        $this->parentIssueId = $parentIssueId;

        return $this;
    }
}
