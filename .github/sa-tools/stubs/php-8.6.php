<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// These declarations let PHPStan resolve native PHP 8.6 classes when it runs on PHP 8.4.

namespace {
    final class StreamPollHandle implements \Io\Poll\Handle
    {
        /** @param resource $stream */
        public function __construct($stream)
        {
        }
    }
}

namespace Time {
    final readonly class Duration
    {
        public static function fromMicroseconds(int $microseconds): self
        {
        }
    }
}

namespace Io\Poll {
    final class Context
    {
        public function __construct(Backend $backend = Backend::Auto)
        {
        }

        public function add(Handle $handle, array $events, mixed $data = null): Watcher
        {
        }

        /** @return list<Watcher> */
        public function wait(?\Time\Duration $timeout = null, ?int $maxEvents = null): array
        {
        }
    }
}
