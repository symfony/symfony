<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\EventListener;

use Bakame\Http\StructuredFields\Item;
use Bakame\Http\StructuredFields\StructuredFieldError;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\LockFactory;

/**
 * Replays buffered controller responses for retries of an authorized operation.
 *
 * @experimental
 */
final class IdempotencyListener implements EventSubscriberInterface
{
    /**
     * @param \Closure(Request): ?string $resolveScope Returns the authorized caller's scope, or null to disable replay for this request
     * @param int                        $ttl          How long to keep a completed response, in seconds
     */
    public function __construct(
        private readonly LockFactory $lockFactory,
        private readonly CacheItemPoolInterface $pool,
        private readonly \Closure $resolveScope,
        private readonly int $ttl = 86400,
    ) {
        if (!class_exists(Item::class)) {
            throw new \LogicException('The IdempotencyListener requires the "bakame/http-structured-fields" package. Try running "composer require bakame/http-structured-fields".');
        }
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || null === $scope = ($this->resolveScope)($request)) {
            return;
        }

        $values = $request->headers->all('Idempotency-Key');
        try {
            $key = 1 === \count($values) ? Item::fromRfc9651($values[0])->value() : null;
        } catch (StructuredFieldError $e) {
            throw new BadRequestHttpException('Invalid Idempotency-Key header.', $e);
        }

        if (!\is_string($key)) {
            throw new BadRequestHttpException('The Idempotency-Key header must contain a single structured field string.');
        }

        $id = hash('sha256', serialize([$scope, $request->getMethod(), $request->getSchemeAndHttpHost(), $request->getRequestUri(), $key]));
        $body = $request->getContent();
        if ('' === $body && ($request->request->count() || $request->files->count())) {
            throw new BadRequestHttpException('The raw request body is required to compare idempotent requests.');
        }

        $fingerprint = hash('sha256', $body);
        $controller = $event->getController();

        $event->setController(function (...$arguments) use ($id, $fingerprint, $controller): Response {
            $lock = $this->lockFactory->createLock($id);
            if (!$lock->acquire()) {
                throw new ConflictHttpException('A request with this Idempotency-Key is already being processed.');
            }

            try {
                $item = $this->pool->getItem($id);
                if ($item->isHit()) {
                    [$previous, $response] = $item->get();
                    if ($previous !== $fingerprint) {
                        throw new UnprocessableEntityHttpException('This Idempotency-Key was already used with a different payload.');
                    }

                    return clone $response;
                }

                $response = $controller(...$arguments);
                if (!$response instanceof Response || false === $response->getContent()) {
                    throw new \LogicException('An idempotent controller must return a buffered Response.');
                }

                // Response listeners may modify the response for the current request.
                $item->set([$fingerprint, clone $response])->expiresAfter($this->ttl);
                if (!$this->pool->save($item)) {
                    throw new \RuntimeException('Failed to store the response for the idempotent request.');
                }

                return $response;
            } finally {
                $lock->release();
            }
        }, $event->getAttributes('*'));
    }

    public static function getSubscribedEvents(): array
    {
        // Resolve the scope only after controller authorization.
        return [KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', -11000]];
    }
}
