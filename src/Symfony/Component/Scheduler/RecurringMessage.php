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

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\MessageProviderInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

final class RecurringMessage implements MessageProviderInterface
{
    private string $id;

    private function __construct(
        private readonly TriggerInterface $trigger,
        private readonly MessageProviderInterface $provider,
    ) {
    }

    /**
     * Sets the trigger frequency.
     *
     * Supported frequency formats:
     *
     *  * An integer to define the frequency as a number of seconds;
     *  * An ISO 8601 duration format;
     *  * A relative date format as supported by \DateInterval;
     *  * A \DateInterval instance.
     *
     * @param MessageProviderInterface|object $message A message provider that yields messages or a static message that will be dispatched on every trigger
     *
     * @see https://en.wikipedia.org/wiki/ISO_8601#Durations
     * @see https://php.net/datetime.formats#datetime.formats.relative
     */
    public static function every(string|int|\DateInterval $frequency, object $message, string|\DateTimeImmutable|null $from = null, string|\DateTimeImmutable $until = new \DateTimeImmutable('3000-01-01')): self
    {
        return self::trigger(new PeriodicalTrigger($frequency, $from, $until), $message);
    }

    /**
     * @param MessageProviderInterface|object $message A message provider that yields messages or a static message that will be dispatched on every trigger
     */
    public static function cron(string $expression, object $message, \DateTimeZone|string|null $timezone = null): self
    {
        // a hashed part starts a field ("#", "#(0-2)", "#daily"...); "1#2" is the standard "nth weekday" syntax
        if (!preg_match('/(?:^|\s)#/', $expression)) {
            return self::trigger(CronExpressionTrigger::fromSpec($expression, null, $timezone), $message);
        }

        $subject = self::unwrap($message);

        if (!$subject instanceof \Stringable) {
            throw new InvalidArgumentException('A message must be stringable to use "hashed" cron expressions.');
        }

        return self::trigger(CronExpressionTrigger::fromSpec($expression, (string) $subject, $timezone), $message);
    }

    /**
     * @param MessageProviderInterface|object $message A message provider that yields messages or a static message that will be dispatched on every trigger
     */
    public static function trigger(TriggerInterface $trigger, object $message): self
    {
        if ($message instanceof MessageProviderInterface) {
            return new self($trigger, $message);
        }

        return new self($trigger, new StaticMessageProvider([$message], strtr(substr(base64_encode(hash('xxh128', serialize($message), true)), 0, 7), '/+', '._'), self::describe($message)));
    }

    /**
     * Changes the message to dispatch, but keeps a trigger and an identifier that depend on the original message.
     *
     * @internal
     */
    public function withMessage(object $message): self
    {
        return new self($this->trigger, new StaticMessageProvider([$message], $this->getId(), self::describe($message)));
    }

    public function withJitter(int $maxSeconds = 60): self
    {
        return new self(new JitterTrigger($this->trigger, $maxSeconds, $this->getId()), $this->provider);
    }

    /**
     * Unique identifier for this message's context.
     */
    public function getId(): string
    {
        if (isset($this->id)) {
            return $this->id;
        }

        $trigger = $this->trigger instanceof AbstractDecoratedTrigger ? $this->trigger->inner() : $this->trigger;

        return $this->id = hash('crc32c', implode('', [
            $this->provider::class,
            $this->provider->getId(),
            $this->trigger::class,
            (string) $this->trigger,
            $trigger instanceof CronExpressionTrigger ? $trigger->getTimezone() : '',
            $trigger instanceof PeriodicalTrigger ? $trigger->getScheduleBounds() : '',
        ]));
    }

    public function getMessages(MessageContext $context): iterable
    {
        return $this->provider->getMessages($context);
    }

    public function getProvider(): MessageProviderInterface
    {
        return $this->provider;
    }

    public function getTrigger(): TriggerInterface
    {
        return $this->trigger;
    }

    private static function unwrap(object $message): object
    {
        return $message instanceof Envelope ? $message->getMessage() : $message;
    }

    private static function describe(object $message): string
    {
        $subject = self::unwrap($message);
        $description = $subject::class;
        if ($subject instanceof \Stringable) {
            try {
                $description .= " ($subject)";
            } catch (\Exception) {
            }
        }

        return $description;
    }
}
