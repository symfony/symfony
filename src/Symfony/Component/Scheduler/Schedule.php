<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Exception\LogicException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class Schedule implements ScheduleProviderInterface
{
    /** @var array<string,RecurringMessage> */
    private array $messages = [];
    private ?LockInterface $lock = null;
    private ?CacheInterface $state = null;
    private bool $shouldRestart = false;
    private bool $onlyLastMissed = false;
    private ?\DateInterval $maxRunDelay = null;
    private ?EventDispatcher $listeners = null;

    /**
     * @param EventDispatcherInterface|null $dispatcher Passing a dispatcher is deprecated since Symfony 8.2
     */
    public function __construct(?EventDispatcherInterface $dispatcher = null)
    {
        if (null !== $dispatcher) {
            trigger_deprecation('symfony/scheduler', '8.2', 'Passing an event dispatcher to "%s()" is deprecated, the argument will be removed in 9.0.', __METHOD__);
        }
    }

    public function __clone()
    {
        if (null !== $this->listeners) {
            $this->listeners = clone $this->listeners;
        }
    }

    /**
     * @deprecated since Symfony 8.2, clone the schedule or use "add()" on a new Schedule instead
     */
    public function with(RecurringMessage $message, RecurringMessage ...$messages): static
    {
        trigger_deprecation('symfony/scheduler', '8.2', 'The "%s()" method is deprecated and will be removed in 9.0, clone the schedule or use "add()" on a new "%s" instead.', __METHOD__, self::class);

        return static::doAdd(new self(), $message, ...$messages);
    }

    /**
     * @return $this
     */
    public function add(RecurringMessage $message, RecurringMessage ...$messages): static
    {
        $this->setRestart(true);

        return static::doAdd($this, $message, ...$messages);
    }

    private static function doAdd(self $schedule, RecurringMessage $message, RecurringMessage ...$messages): static
    {
        foreach ([$message, ...$messages] as $m) {
            if (isset($schedule->messages[$m->getId()])) {
                throw new LogicException('Duplicated schedule message.');
            }

            $schedule->messages[$m->getId()] = $m;
        }

        return $schedule;
    }

    /**
     * @return $this
     */
    public function remove(RecurringMessage $message): static
    {
        unset($this->messages[$message->getId()]);
        $this->setRestart(true);

        return $this;
    }

    /**
     * @return $this
     */
    public function removeById(string $id): static
    {
        unset($this->messages[$id]);
        $this->setRestart(true);

        return $this;
    }

    /**
     * @return $this
     */
    public function clear(): static
    {
        $this->messages = [];
        $this->setRestart(true);

        return $this;
    }

    /**
     * @return $this
     */
    public function lock(LockInterface $lock): static
    {
        $this->lock = $lock;

        return $this;
    }

    public function getLock(): ?LockInterface
    {
        return $this->lock;
    }

    /**
     * @return $this
     */
    public function stateful(CacheInterface $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getState(): ?CacheInterface
    {
        return $this->state;
    }

    /**
     * @return $this
     */
    public function processOnlyLastMissedRun(bool $onlyLastMissed): static
    {
        $this->onlyLastMissed = $onlyLastMissed;

        return $this;
    }

    public function shouldProcessOnlyLastMissedRun(): bool
    {
        return $this->onlyLastMissed;
    }

    /**
     * Sets how late a run may start: a run that is due for longer than this delay is skipped instead of started.
     *
     * @param \DateInterval|string|int|null $delay A date interval, a number of seconds, an ISO 8601 duration like "PT30M", a relative date string like "30 minutes", or null to never skip a run
     *
     * @return $this
     */
    public function maxRunDelay(\DateInterval|string|int|null $delay): static
    {
        if (\is_int($delay) || \is_string($delay) && ctype_digit($delay)) {
            if (0 >= $delay = (int) $delay) {
                throw new InvalidArgumentException(\sprintf('The maximum run delay must be a positive number of seconds, %d given.', $delay));
            }

            $delay = new \DateInterval('PT'.$delay.'S');
        } elseif (\is_string($delay)) {
            try {
                $delay = 'P' === ($delay[0] ?? '') ? new \DateInterval($delay) : \DateInterval::createFromDateString($delay);
            } catch (\Exception $e) {
                throw new InvalidArgumentException(\sprintf('Invalid maximum run delay "%s": a number of seconds, an ISO 8601 duration or a relative date string like "30 minutes" is expected.', $delay), 0, $e);
            }
        }

        if (null !== $delay && ($origin = new \DateTimeImmutable('@0'))->add($delay) <= $origin) {
            throw new InvalidArgumentException('The maximum run delay must be a positive duration.');
        }

        // the length of a month depends on the date: "1 month -30 days" is one day in January and minus two days in February
        if (null !== $delay && ($delay->invert || 0 > min($delay->y, $delay->m, $delay->d, $delay->h, $delay->i, $delay->s, $delay->f))) {
            throw new InvalidArgumentException('The maximum run delay cannot mix positive and negative parts.');
        }

        $this->maxRunDelay = $delay;

        return $this;
    }

    public function getMaxRunDelay(): ?\DateInterval
    {
        return $this->maxRunDelay;
    }

    /**
     * @return array<RecurringMessage>
     */
    public function getRecurringMessages(): array
    {
        return array_values($this->messages);
    }

    /**
     * @return $this
     */
    public function getSchedule(): static
    {
        return $this;
    }

    public function before(callable $listener, int $priority = 0): static
    {
        ($this->listeners ??= new EventDispatcher())->addListener(PreRunEvent::class, $listener, $priority);

        return $this;
    }

    public function after(callable $listener, int $priority = 0): static
    {
        ($this->listeners ??= new EventDispatcher())->addListener(PostRunEvent::class, $listener, $priority);

        return $this;
    }

    public function onFailure(callable $listener, int $priority = 0): static
    {
        ($this->listeners ??= new EventDispatcher())->addListener(FailureEvent::class, $listener, $priority);

        return $this;
    }

    /**
     * Returns the dispatcher holding the listeners registered on this schedule, if any.
     *
     * @internal
     */
    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->listeners;
    }

    public function shouldRestart(): bool
    {
        return $this->shouldRestart;
    }

    public function setRestart(bool $shouldRestart): bool
    {
        return $this->shouldRestart = $shouldRestart;
    }
}
