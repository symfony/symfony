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

use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://developer.atlassian.com/cloud/jira/platform/rest/v3/api-group-issues/#api-rest-api-3-issue-post-request
 */
final class JiraOptions implements MessageOptionsInterface
{
    private ?array $fields = null;
    private ?array $properties = null;
    private ?array $transition = null;
    private ?array $update = null;
    private ?bool $updateHistory = null;

    public function toArray(): array
    {
        $options = [
            'fields' => $this->fields,
            'properties' => $this->properties,
            'transition' => $this->transition,
            'update' => $this->update,
        ];

        return array_filter($options, static fn ($value): bool => (bool) $value);
    }

    public function getRecipientId(): ?string
    {
        return $this->fields['project']['id'] ?? $this->fields['project']['key'] ?? null;
    }

    public function assignee(?array $assignee): static
    {
        return $this->customField('assignee', $assignee);
    }

    /**
     * @param array<File>|null $attachment
     */
    public function attachment(?array $attachment): static
    {
        return $this->customField('attachment', $attachment);
    }

    public function description(?array $description): static
    {
        return $this->customField('description', $description);
    }

    public function dueDate(?string $dueDate): static
    {
        return $this->customField('duedate', $dueDate);
    }

    public function issueRestriction(?array $issueRestriction): static
    {
        return $this->customField('issuerestriction', $issueRestriction);
    }

    public function issueType(array $issueType): static
    {
        return $this->customField('issuetype', $issueType);
    }

    public function labels(?array $labels): static
    {
        return $this->customField('labels', $labels);
    }

    public function parent(?array $parent): static
    {
        return $this->customField('parent', $parent);
    }

    public function priority(?array $priority): static
    {
        return $this->customField('priority', $priority);
    }

    public function project(array $project): static
    {
        return $this->customField('project', $project);
    }

    public function reporter(?array $reporter): static
    {
        return $this->customField('reporter', $reporter);
    }

    public function summary(string $summary): static
    {
        return $this->customField('summary', $summary);
    }

    public function customField(string $key, mixed $value): static
    {
        $this->fields[$key] = $value;

        return $this;
    }

    public function properties(?array $properties): static
    {
        $this->properties = $properties;

        return $this;
    }

    public function transition(?array $transition): static
    {
        $this->transition = $transition;

        return $this;
    }

    public function update(?array $update): static
    {
        $this->update = $update;

        return $this;
    }

    public function getUpdateHistory(): ?bool
    {
        return $this->updateHistory;
    }

    public function updateHistory(?bool $updateHistory): static
    {
        $this->updateHistory = $updateHistory;

        return $this;
    }
}
