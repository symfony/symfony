<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Kafka\Transport;

use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

final class KafkaStamp implements NonSendableStampInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly ?string $key = null,
        public readonly ?int $partition = null,
        public readonly array $headers = [],
    ) {
        if (null !== $partition && $partition < 0) {
            throw new InvalidArgumentException('The Kafka partition must be non-negative.');
        }
    }
}
