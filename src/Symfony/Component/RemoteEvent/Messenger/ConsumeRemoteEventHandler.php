<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Messenger;

use Psr\Container\ContainerInterface;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Exception\LogicException;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ConsumeRemoteEventHandler
{
    public function __construct(
        private readonly ContainerInterface $consumers,
    ) {
    }

    public function __invoke(ConsumeRemoteEventMessage $message): void
    {
        $type = $message->getType();

        if (!$this->consumers->has($type)) {
            throw new LogicException(\sprintf('Unable to find a consumer for message of type "%s".', $type));
        }
        $consumers = $this->consumers->get($type);

        // a single consumer is stored as-is, so that a locator built by hand keeps working;
        // the instanceof check comes first because a consumer may itself be traversable
        if ($consumers instanceof ConsumerInterface || !is_iterable($consumers)) {
            $consumers = [$consumers];
        }

        $consumed = false;
        foreach ($consumers as $consumer) {
            if (!$consumer instanceof ConsumerInterface) {
                throw new LogicException(\sprintf('The consumer "%s" for message of type "%s" must implement "%s".', get_debug_type($consumer), $type, ConsumerInterface::class));
            }

            $consumer->consume($message->getEvent());
            $consumed = true;
        }

        if (!$consumed) {
            throw new LogicException(\sprintf('Unable to find a consumer for message of type "%s".', $type));
        }
    }
}
