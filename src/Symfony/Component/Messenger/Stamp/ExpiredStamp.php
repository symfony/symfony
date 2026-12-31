<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Stamp;

/**
 * Marks a message that was discarded because its {@see ExpirationStamp} deadline has passed.
 */
final class ExpiredStamp implements NonSendableStampInterface
{
}
