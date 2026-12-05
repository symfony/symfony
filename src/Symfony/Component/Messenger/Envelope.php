<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * A message wrapped in an envelope with stamps (configurations, markers, ...).
 *
 * @author Maxime Steinhausser <maxime.steinhausser@gmail.com>
 *
 * @template-covariant TMessage of object = object
 */
final class Envelope
{
    /**
     * @var array<class-string<StampInterface>, list<StampInterface>>
     */
    private array $stamps = [];

    /**
     * @param TMessage         $message
     * @param StampInterface[] $stamps
     */
    public function __construct(
        private object $message,
        array $stamps = [],
    ) {
        foreach ($stamps as $stamp) {
            $this->stamps[$stamp::class][] = $stamp;
        }
    }

    /**
     * Makes sure the message is in an Envelope and adds the given stamps.
     *
     * @template TNewMessage of object
     *
     * @param TNewMessage|Envelope<TNewMessage> $message
     * @param StampInterface[]                  $stamps
     *
     * @return Envelope<TNewMessage>
     */
    public static function wrap(object $message, array $stamps = []): self
    {
        /** @var Envelope<TNewMessage> $envelope */
        $envelope = $message instanceof self ? $message : new self($message);

        return $envelope->with(...$stamps);
    }

    /**
     * Adds one or more stamps.
     */
    public function with(StampInterface ...$stamps): static
    {
        $cloned = clone $this;

        foreach ($stamps as $stamp) {
            $cloned->stamps[$stamp::class][] = $stamp;
        }

        return $cloned;
    }

    /**
     * Removes all stamps of the given class.
     */
    public function withoutAll(string $stampFqcn): static
    {
        $cloned = clone $this;

        unset($cloned->stamps[$stampFqcn]);

        return $cloned;
    }

    /**
     * Removes all stamps that implement the given type.
     */
    public function withoutStampsOfType(string $type): static
    {
        $cloned = clone $this;

        foreach ($cloned->stamps as $class => $stamps) {
            if ($class === $type || is_subclass_of($class, $type)) {
                unset($cloned->stamps[$class]);
            }
        }

        return $cloned;
    }

    /**
     * @template TStamp of StampInterface
     *
     * @param class-string<TStamp> $stampFqcn
     *
     * @return TStamp|null
     */
    public function last(string $stampFqcn): ?StampInterface
    {
        return isset($this->stamps[$stampFqcn]) ? end($this->stamps[$stampFqcn]) : null;
    }

    /**
     * @template TStamp of StampInterface
     *
     * @param class-string<TStamp>|null $stampFqcn
     *
     * @return ($stampFqcn is null ? array<class-string<StampInterface>, list<StampInterface>> : list<TStamp>)
     */
    public function all(?string $stampFqcn = null): array
    {
        if (null !== $stampFqcn) {
            return $this->stamps[$stampFqcn] ?? [];
        }

        return $this->stamps;
    }

    /**
     * @return TMessage
     */
    public function getMessage(): object
    {
        return $this->message;
    }

    public function __wakeup(): void
    {
        if (!isset($this->message)) {
            throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
        }

        // serialize() binds nothing of an envelope by reference, and a reference would let the clones of another envelope change this one
        $properties = get_mangled_object_vars($this);

        foreach (array_keys($properties) as $name) {
            if (\ReflectionReference::fromArrayElement($properties, $name)) {
                throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
            }
        }

        foreach ($this->stamps as $class => $stamps) {
            if (!\is_array($stamps) || !$stamps || \ReflectionReference::fromArrayElement($this->stamps, $class)) {
                throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
            }

            foreach ($stamps as $i => $stamp) {
                if ($stamp instanceof \__PHP_Incomplete_Class) {
                    // the class of the stamp is missing, or unserialize() was not allowed to load it
                    $stampClass = ((array) $stamp)['__PHP_Incomplete_Class_Name'] ?? null;
                } else {
                    $stampClass = $stamp instanceof StampInterface ? $stamp::class : null;
                }

                if ($class !== $stampClass || \ReflectionReference::fromArrayElement($stamps, $i)) {
                    throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
                }
            }
        }
    }
}
