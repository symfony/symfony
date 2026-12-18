<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gitlab;

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://docs.gitlab.com/api/issues/#create-an-issue
 */
final class GitlabOptions implements MessageOptionsInterface
{
    private ?string $projectId = null;
    private ?string $title = null;
    private ?int $assigneeId = null;
    private ?array $assigneeIds = null;
    private ?bool $confidential = null;
    private ?string $createdAt = null;
    private ?string $description = null;
    private ?string $discussionToResolve = null;
    private ?string $dueDate = null;
    private ?int $epicId = null;
    private int|string|null $iid = null;
    private ?string $issueType = null;
    private ?string $labels = null;
    private ?int $mergeRequestToResolveDiscussionsOf = null;
    private ?int $milestoneId = null;
    private ?string $milestone = null;
    private ?string $severity = null;
    private ?string $startDate = null;
    private ?int $weight = null;

    public function toArray(): array
    {
        $options = [
            'id' => $this->projectId,
            'title' => $this->title,
            'assignee_id' => $this->assigneeId,
            'assignee_ids' => $this->assigneeIds,
            'confidential' => $this->confidential,
            'created_at' => $this->createdAt,
            'description' => $this->description,
            'discussion_to_resolve' => $this->discussionToResolve,
            'due_date' => $this->dueDate,
            'epic_id' => $this->epicId,
            'iid' => $this->iid,
            'issue_type' => $this->issueType,
            'labels' => $this->labels,
            'merge_request_to_resolve_discussions_of' => $this->mergeRequestToResolveDiscussionsOf,
            'milestone_id' => $this->milestoneId,
            'milestone' => $this->milestone,
            'severity' => $this->severity,
            'start_date' => $this->startDate,
            'weight' => $this->weight,
        ];

        return array_filter($options, static fn ($value) => null !== $value && '' !== $value);
    }

    public function getRecipientId(): ?string
    {
        return $this->projectId;
    }

    public function projectId(?string $projectId): static
    {
        $this->projectId = $projectId;

        return $this;
    }

    public function assigneeId(?int $assigneeId): static
    {
        $this->assigneeId = $assigneeId;

        return $this;
    }

    /**
     * @param int[]|null $assigneeIds
     */
    public function assigneeIds(?array $assigneeIds): static
    {
        $this->assigneeIds = $assigneeIds;

        return $this;
    }

    public function confidential(?bool $confidential): static
    {
        $this->confidential = $confidential;

        return $this;
    }

    public function createdAt(?string $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function discussionToResolve(?string $discussionToResolve): static
    {
        $this->discussionToResolve = $discussionToResolve;

        return $this;
    }

    public function dueDate(?string $dueDate): static
    {
        $this->dueDate = $dueDate;

        return $this;
    }

    public function epicId(?int $epicId): static
    {
        $this->epicId = $epicId;

        return $this;
    }

    public function iid(int|string|null $iid): static
    {
        $this->iid = $iid;

        return $this;
    }

    public function issueType(?string $issueType): static
    {
        $this->issueType = $issueType;

        return $this;
    }

    public function labels(?string $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    public function mergeRequestToResolveDiscussionsOf(?int $mergeRequestToResolveDiscussionsOf): static
    {
        $this->mergeRequestToResolveDiscussionsOf = $mergeRequestToResolveDiscussionsOf;

        return $this;
    }

    public function milestoneId(?int $milestoneId): static
    {
        $this->milestoneId = $milestoneId;

        return $this;
    }

    public function milestone(?string $milestone): static
    {
        $this->milestone = $milestone;

        return $this;
    }

    public function severity(?string $severity): static
    {
        $this->severity = $severity;

        return $this;
    }

    public function startDate(?string $startDate): static
    {
        $this->startDate = $startDate;

        return $this;
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function weight(?int $weight): static
    {
        $this->weight = $weight;

        return $this;
    }
}
