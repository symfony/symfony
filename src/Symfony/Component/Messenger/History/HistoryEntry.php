<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\History;

/**
 * Describes one attempt of a worker to handle a message.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class HistoryEntry
{
    /**
     * @param int                                                       $duration        The time the attempt took, in milliseconds
     * @param string|null                                               $error           The class and the message of the exception that made the attempt fail, null when the message was handled
     * @param array{body: string, headers?: array<string, string>}|null $encodedEnvelope The message, encoded without the stamps of its delivery, null when it was not kept
     * @param string|null                                               $id              The id the store gave to the entry, null when the entry is not stored yet
     */
    public function __construct(
        public readonly string $messageClass,
        public readonly string $transportName,
        public readonly \DateTimeImmutable $handledAt,
        public readonly int $duration,
        public readonly int $retryCount = 0,
        public readonly ?string $error = null,
        public readonly ?array $encodedEnvelope = null,
        public readonly ?string $id = null,
    ) {
    }
}
