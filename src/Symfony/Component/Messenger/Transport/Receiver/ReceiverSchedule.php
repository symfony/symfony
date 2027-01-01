<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Transport\Receiver;

use Symfony\Component\Messenger\Exception\InvalidArgumentException;

/**
 * @internal
 */
final class ReceiverSchedule
{
    private array $groups = [];
    private array $positions = [];
    private array $offsets = [];
    private array $counts = [];

    /**
     * @param array<string, ReceiverInterface> $receivers
     * @param array<string, int>               $priorities
     * @param array<string, positive-int>      $weights
     */
    public function __construct(
        private readonly array $receivers,
        array $priorities,
        private readonly array $weights,
    ) {
        if ($unknown = array_diff_key($priorities + $weights, $receivers)) {
            throw new InvalidArgumentException(\sprintf('Unknown receiver "%s".', array_key_first($unknown)));
        }

        foreach ($receivers as $name => $receiver) {
            $priority = $priorities[$name] ?? 0;
            if (!\is_int($priority) || !\is_int($weights[$name] ?? 1) || ($weights[$name] ?? 1) < 1) {
                throw new InvalidArgumentException(\sprintf('Receiver "%s" must have an integer priority and a positive integer weight.', $name));
            }

            $this->groups[$priority][] = $name;
            $this->positions[$name] = [$priority, \count($this->groups[$priority]) - 1];
            $this->offsets[$priority] = 0;
            $this->counts[$priority] = 0;
        }
        krsort($this->groups);
    }

    /**
     * @return \Generator<string, ReceiverInterface>
     */
    public function receivers(): \Generator
    {
        foreach ($this->groups as $priority => $names) {
            $offset = $this->offsets[$priority];
            for ($i = 0, $size = \count($names); $i < $size; ++$i) {
                $name = $names[($offset + $i) % $size];
                yield $name => $this->receivers[$name];
            }
        }
    }

    public function fetched(string|int $name): void
    {
        [$priority, $index] = $this->positions[$name];
        if ($this->offsets[$priority] !== $index) {
            $this->offsets[$priority] = $index;
            $this->counts[$priority] = 0;
        }

        if (++$this->counts[$priority] >= ($this->weights[$name] ?? 1)) {
            $this->offsets[$priority] = ($index + 1) % \count($this->groups[$priority]);
            $this->counts[$priority] = 0;
        }
    }
}
