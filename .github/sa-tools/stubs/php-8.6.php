<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// These declarations let PHPStan resolve native PHP 8.6 classes and functions when it runs on PHP 8.4.

namespace {
    // ext-sodium declares these only when built against libsodium 1.0.22 or later

    function sodium_crypto_kem_keypair(): string
    {
    }

    function sodium_crypto_kem_seed_keypair(#[\SensitiveParameter] string $seed): string
    {
    }

    function sodium_crypto_kem_secretkey(#[\SensitiveParameter] string $key_pair): string
    {
    }

    function sodium_crypto_kem_publickey(#[\SensitiveParameter] string $key_pair): string
    {
    }

    /** @return array{string, string} */
    function sodium_crypto_kem_enc(string $public_key): array
    {
    }

    function sodium_crypto_kem_dec(string $ciphertext, #[\SensitiveParameter] string $secret_key): string
    {
    }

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
