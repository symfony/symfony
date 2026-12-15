<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken\Exception;

/**
 * Signals a fetch failure that may succeed on a later attempt.
 */
final class TransientTokenFetchException extends TokenFetchException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?\DateTimeImmutable $retryAfter = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getRetryAfter(): ?\DateTimeImmutable
    {
        return $this->retryAfter;
    }
}
