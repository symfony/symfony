<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Fixtures;

use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequest;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordRequestStorageInterface;

class InMemoryResetPasswordRequestStorage implements ResetPasswordRequestStorageInterface
{
    /** @var array<string, ResetPasswordRequest> */
    public array $requests = [];
    public ?\Closure $parallelRequest = null;

    public function save(ResetPasswordRequest $request): bool
    {
        if (isset($this->requests[$request->selector])) {
            return false;
        }

        $this->requests[$request->selector] = $request;

        return true;
    }

    public function find(string $selector): ?ResetPasswordRequest
    {
        return $this->requests[$selector] ?? null;
    }

    public function findLatest(string $userIdentifier): ?ResetPasswordRequest
    {
        $latest = null;
        foreach ($this->requests as $request) {
            if ($userIdentifier === $request->userIdentifier && (!$latest || $latest->requestedAt <= $request->requestedAt)) {
                $latest = $request;
            }
        }

        if ($parallelRequest = $this->parallelRequest) {
            $this->parallelRequest = null;
            $parallelRequest();
        }

        return $latest;
    }

    public function removeAll(string $userIdentifier): void
    {
        $this->requests = array_filter($this->requests, static fn ($request) => $userIdentifier !== $request->userIdentifier);
    }
}
