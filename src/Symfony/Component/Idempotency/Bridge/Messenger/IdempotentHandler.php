<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Bridge\Messenger;

use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\OutcomePersistenceException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;
use Symfony\Component\Idempotency\IdempotencyInterface;
use Symfony\Component\Idempotency\IdempotencyKey;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * @experimental
 */
final class IdempotentHandler
{
    /**
     * @param \Closure(object): mixed          $handler
     * @param \Closure(object): IdempotencyKey $resolveKey
     * @param \Closure(object): string         $fingerprint
     */
    public function __construct(
        private readonly IdempotencyInterface $idempotency,
        private readonly \Closure $handler,
        private readonly \Closure $resolveKey,
        private readonly \Closure $fingerprint,
    ) {
    }

    public function __invoke(object $message): mixed
    {
        $key = ($this->resolveKey)($message);
        $fingerprint = ($this->fingerprint)($message);

        try {
            return $this->idempotency->execute($key, fn () => ($this->handler)($message), $fingerprint);
        } catch (IdempotencyConflictException|UnknownOutcomeException|OutcomePersistenceException $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
    }
}
