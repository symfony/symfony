<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger;

/**
 * Gives access to the envelope of the message being handled.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface HandledEnvelopeProviderInterface
{
    /**
     * Returns the envelope of the message being handled, or null when no message is being handled.
     */
    public function getHandledEnvelope(): ?Envelope;
}
