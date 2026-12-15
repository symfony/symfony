<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency;

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\OperationInProgressException;
use Symfony\Component\Idempotency\Exception\OutcomePersistenceException;
use Symfony\Component\Idempotency\Exception\StalePermitException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;
use Symfony\Component\Idempotency\Storage\Record;
use Symfony\Component\Idempotency\Storage\StorageInterface;

/**
 * @experimental
 */
final class Idempotency implements IdempotencyInterface
{
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly int $executionTimeout = 60,
        private readonly int $resultTtl = 86400,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
        if ($executionTimeout < 1 || $resultTtl < 1) {
            throw new \InvalidArgumentException('Execution timeout and result TTL must be positive.');
        }
    }

    public function execute(IdempotencyKey $key, callable $operation, ?string $fingerprint = null): mixed
    {
        $permit = $this->begin($key, $fingerprint);
        if ($permit instanceof Replay) {
            return $permit->result;
        }

        try {
            $result = $operation();
        } catch (\Throwable $e) {
            try {
                $this->fail($permit);
            } catch (\Throwable) {
                throw new OutcomePersistenceException('Could not record the failed operation. Reconcile before retrying.', 0, $e);
            }

            throw $e;
        }

        try {
            $this->complete($permit, $result);
        } catch (\Throwable $e) {
            throw new OutcomePersistenceException('The operation returned but its result could not be confirmed. Reconcile before retrying.', 0, $e);
        }

        return $result;
    }

    public function begin(IdempotencyKey $key, ?string $fingerprint = null): ExecutionPermit|Replay
    {
        $fingerprint = null === $fingerprint ? null : hash('sha256', $fingerprint);

        for ($i = 0; $i < 8; ++$i) {
            $record = $this->storage->read($key->id);
            $now = $this->now();
            if ($record && !(IdempotencyState::Completed === $record->state && $record->deadline <= $now)) {
                if ($fingerprint !== $record->fingerprint) {
                    throw new IdempotencyConflictException('This key was used with different inputs.');
                }

                if (IdempotencyState::Completed === $record->state) {
                    return new Replay(json_decode($record->result, true, flags: \JSON_THROW_ON_ERROR));
                }

                if (IdempotencyState::InProgress === $record->state) {
                    if ($record->deadline > $now) {
                        throw new OperationInProgressException('The operation is already running.');
                    }

                    // A missing completion tells us nothing about external effects.
                    $unknown = new Record(self::version(), $fingerprint, IdempotencyState::Unknown);
                    if (!$this->storage->compareAndSwap($key->id, $record->version, $unknown)) {
                        continue;
                    }
                    $record = $unknown;
                }

                if (IdempotencyState::Unknown === $record->state) {
                    throw new UnknownOutcomeException($record->version);
                }
            }

            $claim = new Record(self::version(), $fingerprint, IdempotencyState::InProgress, $now + $this->executionTimeout);
            if ($this->storage->compareAndSwap($key->id, $record?->version, $claim)) {
                return new ExecutionPermit($key, $claim->version);
            }
        }

        throw new OperationInProgressException('The operation changed concurrently.');
    }

    public function complete(ExecutionPermit $permit, mixed $result): void
    {
        $this->finish($permit, IdempotencyState::Completed, self::encode($result));
    }

    public function fail(ExecutionPermit $permit, FailureDisposition $disposition = FailureDisposition::Unknown): void
    {
        $this->finish($permit, FailureDisposition::SafeToRetry === $disposition ? IdempotencyState::Failed : IdempotencyState::Unknown);
    }

    /**
     * Record a result confirmed independently by the application.
     */
    public function confirmResult(IdempotencyKey $key, string $version, mixed $result): void
    {
        $this->resolve($key, $version, self::encode($result));
    }

    /**
     * Only safe when the original attempt cannot produce an effect anymore.
     */
    public function allowRetry(IdempotencyKey $key, string $version): void
    {
        $this->resolve($key, $version, null);
    }

    private function resolve(IdempotencyKey $key, string $version, ?string $result): void
    {
        $record = $this->storage->read($key->id);
        if (!$record || IdempotencyState::Unknown !== $record->state || $record->version !== $version) {
            throw new StalePermitException('The outcome is no longer awaiting this decision.');
        }

        $this->replace($key, $record, null === $result ? IdempotencyState::Failed : IdempotencyState::Completed, $result);
    }

    private function finish(ExecutionPermit $permit, IdempotencyState $state, ?string $result = null): void
    {
        $record = $this->storage->read($permit->key->id);
        $now = $this->now();
        if (!$record || $permit->version !== $record->version || IdempotencyState::InProgress !== $record->state || $record->deadline <= $now) {
            throw new StalePermitException('The permit is no longer valid.');
        }

        $this->replace($permit->key, $record, $state, $result);
    }

    private function replace(IdempotencyKey $key, Record $record, IdempotencyState $state, ?string $result): void
    {
        $next = new Record(self::version(), $record->fingerprint, $state, null === $result ? null : $this->now() + $this->resultTtl, $result);
        if (!$this->storage->compareAndSwap($key->id, $record->version, $next)) {
            throw new StalePermitException('The operation has changed.');
        }
    }

    private static function encode(mixed $result): string
    {
        self::validate($result, 32);
        $encoded = json_encode($result, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        if (\strlen($encoded) > 65536) {
            throw new \LengthException('The encoded result exceeds 64 KiB.');
        }

        return $encoded;
    }

    private static function validate(mixed $value, int $depth): void
    {
        if (\is_array($value) && $depth > 0) {
            foreach ($value as $element) {
                self::validate($element, $depth - 1);
            }
        } elseif (null !== $value && !\is_scalar($value)) {
            throw new \UnexpectedValueException('Only null, scalars and arrays up to 32 levels deep are supported.');
        }
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    private static function version(): string
    {
        return bin2hex(random_bytes(16));
    }
}
