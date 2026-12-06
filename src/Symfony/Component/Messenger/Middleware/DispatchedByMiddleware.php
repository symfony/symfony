<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Middleware;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DispatchedByStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Attributes the dispatched messages to the user of the current security token.
 *
 * A message that already carries a DispatchedByStamp keeps it, and a received message is never attributed.
 * A message dispatched while another one is handled inherits the attribution of that other message rather than getting the user of the current token.
 *
 * This middleware must run before FlowContextMiddleware, so that the attribution is part of the context of the messages dispatched while this one is handled.
 *
 * @see FlowContextMiddleware
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class DispatchedByMiddleware implements MiddlewareInterface
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private ?FlowContextMiddleware $flowContext = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null === $envelope->last(DispatchedByStamp::class)
            && null === $envelope->last(ReceivedStamp::class)
            && null === $this->flowContext?->getHandledEnvelope()?->last(DispatchedByStamp::class)
            && null !== ($token = $this->tokenStorage->getToken())
            && null !== $token->getUser()
        ) {
            $envelope = $envelope->with(new DispatchedByStamp(
                $token->getUserIdentifier(),
                $token instanceof SwitchUserToken ? $token->getOriginalToken()->getUserIdentifier() : null,
            ));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
