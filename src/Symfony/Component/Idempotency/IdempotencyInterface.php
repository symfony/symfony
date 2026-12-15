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

use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\OperationInProgressException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;

/**
 * @experimental
 */
interface IdempotencyInterface
{
    public function execute(IdempotencyKey $key, callable $operation, ?string $fingerprint = null): mixed;

    /**
     * @throws IdempotencyConflictException If the key was used with different inputs
     * @throws OperationInProgressException If another caller owns the operation
     * @throws UnknownOutcomeException      If the operation requires reconciliation
     */
    public function begin(IdempotencyKey $key, ?string $fingerprint = null): ExecutionPermit|Replay;

    public function complete(ExecutionPermit $permit, mixed $result): void;

    public function fail(ExecutionPermit $permit, FailureDisposition $disposition = FailureDisposition::Unknown): void;
}
