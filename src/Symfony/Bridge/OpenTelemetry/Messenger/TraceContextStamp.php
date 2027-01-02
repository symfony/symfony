<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Carries the producer's W3C traceparent across an asynchronous transport.
 */
final class TraceContextStamp implements StampInterface
{
    public function __construct(
        public readonly string $traceparent,
    ) {
    }
}
