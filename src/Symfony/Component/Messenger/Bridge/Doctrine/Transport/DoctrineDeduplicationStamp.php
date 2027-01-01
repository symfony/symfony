<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Transport;

use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Overrides the default message class and encoded body key on a deduplicating Doctrine transport.
 */
final class DoctrineDeduplicationStamp implements NonSendableStampInterface
{
    public function __construct(
        public readonly string $key,
    ) {
    }
}
