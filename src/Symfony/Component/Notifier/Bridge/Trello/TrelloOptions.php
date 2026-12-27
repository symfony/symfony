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

use Symfony\Component\Notifier\Message\MessageOptionsInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://developer.atlassian.com/cloud/trello/rest/api-group-cards/#api-cards-post
 */
final class TrelloOptions implements MessageOptionsInterface
{
    private ?string $name = null;
    private ?string $desc = null;
    private int|float|string|null $pos = null;
    private ?string $due = null;
    private ?string $start = null;
    private ?bool $dueComplete = null;
    private ?string $idList = null;
    private ?array $idMembers = null;
    private ?array $idLabels = null;
    private ?string $urlSource = null;
    private ?string $idCardSource = null;
    private ?string $keepFromSource = null;
    private ?string $address = null;
    private ?string $locationName = null;
    private ?string $coordinates = null;
    private ?string $cardRole = null;

    public function toArray(): array
    {
        $options = [
            'name' => $this->name,
            'desc' => $this->desc,
            'pos' => $this->pos,
            'due' => $this->due,
            'start' => $this->start,
            'dueComplete' => $this->dueComplete,
            'idList' => $this->idList,
            'idMembers' => $this->idMembers,
            'idLabels' => $this->idLabels,
            'urlSource' => $this->urlSource,
            'idCardSource' => $this->idCardSource,
            'keepFromSource' => $this->keepFromSource,
            'address' => $this->address,
            'locationName' => $this->locationName,
            'coordinates' => $this->coordinates,
            'cardRole' => $this->cardRole,
        ];

        return array_filter($options, static fn ($value) => null !== $value && '' !== $value);
    }

    public function getRecipientId(): ?string
    {
        return $this->idList;
    }

    public function name(?string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function desc(?string $desc): static
    {
        $this->desc = $desc;

        return $this;
    }

    public function pos(int|float|string|null $pos): static
    {
        $this->pos = $pos;

        return $this;
    }

    public function due(?string $due): static
    {
        $this->due = $due;

        return $this;
    }

    public function start(?string $start): static
    {
        $this->start = $start;

        return $this;
    }

    public function dueComplete(?bool $dueComplete): static
    {
        $this->dueComplete = $dueComplete;

        return $this;
    }

    /**
     * @param non-empty-string|null $idList
     */
    public function idList(?string $idList): static
    {
        $this->idList = $idList;

        return $this;
    }

    /**
     * @param array<non-empty-string>|null $idMembers
     */
    public function idMembers(?array $idMembers): static
    {
        $this->idMembers = $idMembers;

        return $this;
    }

    /**
     * @param array<non-empty-string>|null $idLabels
     */
    public function idLabels(?array $idLabels): static
    {
        $this->idLabels = $idLabels;

        return $this;
    }

    public function urlSource(?string $urlSource): static
    {
        $this->urlSource = $urlSource;

        return $this;
    }

    public function idCardSource(?string $idCardSource): static
    {
        $this->idCardSource = $idCardSource;

        return $this;
    }

    public function keepFromSource(?string $keepFromSource): static
    {
        $this->keepFromSource = $keepFromSource;

        return $this;
    }

    public function address(?string $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function locationName(?string $locationName): static
    {
        $this->locationName = $locationName;

        return $this;
    }

    public function coordinates(?string $coordinates): static
    {
        $this->coordinates = $coordinates;

        return $this;
    }

    public function cardRole(?string $cardRole): static
    {
        $this->cardRole = $cardRole;

        return $this;
    }
}
