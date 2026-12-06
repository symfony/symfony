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

use Symfony\Component\Messenger\Middleware\OnBehalfOfMiddleware;

/**
 * Holds the identifier of the user who caused a message to be dispatched.
 *
 * It attributes the message to that user and authenticates nobody: no token is restored while the message is handled.
 * Every message dispatched while that one is handled inherits it.
 * Anyone who can write to a transport can set this stamp, like the rest of the message.
 * Grant access based on the stamp only when every transport of the flow signs its messages.
 *
 * @see OnBehalfOfMiddleware
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class OnBehalfOfStamp implements PropagatedStampInterface
{
    /**
     * @param string|null $impersonatorIdentifier The identifier of the user impersonating the one the message is attributed to, if any
     */
    public function __construct(
        private string $userIdentifier,
        private ?string $impersonatorIdentifier = null,
    ) {
    }

    public function getUserIdentifier(): string
    {
        return $this->userIdentifier;
    }

    public function getImpersonatorIdentifier(): ?string
    {
        return $this->impersonatorIdentifier;
    }
}
