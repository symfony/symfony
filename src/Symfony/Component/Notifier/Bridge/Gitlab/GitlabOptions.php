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
    private int|array|null $assigneeIds = null;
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

    public function setProjectId(?string $projectId): static
    {
        $this->projectId = $projectId;

        return $this;
    }

    public function setAssigneeId(?int $assigneeId): static
    {
        $this->assigneeId = $assigneeId;

        return $this;
    }

    public function setAssigneeIds(array|int|null $assigneeIds): static
    {
        $this->assigneeIds = $assigneeIds;

        return $this;
    }

    public function setConfidential(?bool $confidential): static
    {
        $this->confidential = $confidential;

        return $this;
    }

    public function setCreatedAt(?string $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function setDiscussionToResolve(?string $discussionToResolve): static
    {
        $this->discussionToResolve = $discussionToResolve;

        return $this;
    }

    public function setDueDate(?string $dueDate): static
    {
        $this->dueDate = $dueDate;

        return $this;
    }

    public function setEpicId(?int $epicId): static
    {
        $this->epicId = $epicId;

        return $this;
    }

    public function setIid(int|string|null $iid): static
    {
        $this->iid = $iid;

        return $this;
    }

    public function setIssueType(?string $issueType): static
    {
        $this->issueType = $issueType;

        return $this;
    }

    public function setLabels(?string $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    public function setMergeRequestToResolveDiscussionsOf(?int $mergeRequestToResolveDiscussionsOf): static
    {
        $this->mergeRequestToResolveDiscussionsOf = $mergeRequestToResolveDiscussionsOf;

        return $this;
    }

    public function setMilestoneId(?int $milestoneId): static
    {
        $this->milestoneId = $milestoneId;

        return $this;
    }

    public function setMilestone(?string $milestone): static
    {
        $this->milestone = $milestone;

        return $this;
    }

    public function setSeverity(?string $severity): static
    {
        $this->severity = $severity;

        return $this;
    }

    public function setStartDate(?string $startDate): static
    {
        $this->startDate = $startDate;

        return $this;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function setWeight(?int $weight): static
    {
        $this->weight = $weight;

        return $this;
    }
}
