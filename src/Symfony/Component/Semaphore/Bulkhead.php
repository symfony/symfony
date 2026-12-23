<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Semaphore;

use Psr\Log\LoggerInterface;
use Symfony\Component\Semaphore\Exception\BulkheadFullException;
use Symfony\Component\Semaphore\Exception\BulkheadReleaseException;
use Symfony\Component\Semaphore\Exception\InvalidArgumentException;

/**
 * Limits the number of simultaneous calls to a shared resource.
 */
final class Bulkhead
{
    public function __construct(
        private readonly SemaphoreFactory $factory,
        private readonly string $resource,
        private readonly int $limit,
        private readonly float $ttlInSecond = 300.0,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if (1 > $limit) {
            throw new InvalidArgumentException("The limit ($limit) should be greater than 0.");
        }
        if (!is_finite($ttlInSecond) || $ttlInSecond <= 0) {
            throw new InvalidArgumentException('The TTL must be finite and greater than 0.');
        }
    }

    /**
     * Holds a slot until the callback returns or throws, subject to the semaphore's TTL.
     *
     * Consume lazy results inside the callback or the slot will be released too early.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws BulkheadFullException    If no slot is available
     * @throws BulkheadReleaseException If the callback succeeded but releasing the slot failed
     */
    public function execute(callable $callback): mixed
    {
        $semaphore = $this->factory->createSemaphore($this->resource, $this->limit, 1, $this->ttlInSecond, false);
        if (!$semaphore->acquire()) {
            throw new BulkheadFullException(\sprintf('All slots for "%s" are busy.', $this->resource));
        }

        $completed = false;
        try {
            $result = $callback();
            $completed = true;

            return $result;
        } finally {
            try {
                $semaphore->release();
            } catch (\Throwable $e) {
                if ($completed) {
                    throw new BulkheadReleaseException(\sprintf('The operation completed, but releasing the slot for "%s" failed.', $this->resource), 0, $e);
                }

                $this->reportReleaseFailure($e);
            }
        }
    }

    private function reportReleaseFailure(\Throwable $failure): void
    {
        try {
            if ($this->logger) {
                $this->logger->error('Failed to release a slot for "{resource}" after the operation failed.', ['resource' => $this->resource, 'exception' => $failure]);
            } else {
                trigger_error(\sprintf('Failed to release a slot for "%s" after the operation failed: %s', $this->resource, $failure->getMessage()), \E_USER_WARNING);
            }
        } catch (\Throwable) {
            // A logging failure must not mask the callback exception.
        }
    }
}
