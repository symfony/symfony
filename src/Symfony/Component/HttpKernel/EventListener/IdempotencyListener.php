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

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Idempotent;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\StructuredField;
use Symfony\Component\Lock\LockFactory;

/**
 * Replays buffered controller responses for retries of an authorized operation.
 *
 * @experimental
 */
final class IdempotencyListener implements EventSubscriberInterface
{
    private \WeakMap $pending;

    /**
     * @param (\Closure(Request): ?string)|null $resolveScope Returns the authorized caller's scope, or null to disable replay for this request
     * @param int                               $ttl          How long to keep a completed response, in seconds
     */
    public function __construct(
        private readonly LockFactory $lockFactory,
        private readonly CacheItemPoolInterface $pool,
        private readonly ?\Closure $resolveScope = null,
        private readonly int $ttl = 86400,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->pending = new \WeakMap();
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }

        if (null !== $this->resolveScope) {
            if (null === $scope = ($this->resolveScope)($request)) {
                return;
            }
        } elseif ($attribute = $event->getAttributes(Idempotent::class)[0] ?? null) {
            $scope = $request->attributes->get($attribute->scope);
            if (!\is_string($scope) || '' === $scope) {
                throw new \LogicException(\sprintf('The "%s" request attribute must contain the authorized caller identifier.', $attribute->scope));
            }
        } else {
            return;
        }

        $values = $request->headers->all('Idempotency-Key');
        if (1 !== \count($values) || null === $key = StructuredField::parseString($values[0])) {
            throw new BadRequestHttpException('The Idempotency-Key header must contain a single structured field string.');
        }

        $id = hash('sha256', serialize([$scope, $request->getMethod(), $request->getSchemeAndHttpHost(), $request->getRequestUri(), $key]));
        $body = $request->getContent();
        if ('' === $body && ($request->request->count() || $request->files->count())) {
            throw new BadRequestHttpException('The raw request body is required to compare idempotent requests.');
        }

        $fingerprint = hash('sha256', $body);
        $lock = $this->lockFactory->createLock($id);
        if (!$lock->acquire()) {
            throw new ConflictHttpException('A request with this Idempotency-Key is already being processed.');
        }

        try {
            $item = $this->pool->getItem($id);
            if (!$item->isHit()) {
                // Keep the lock until kernel.view has converted the controller result into a response.
                $this->pending[$request] = [$lock, $item, $fingerprint];

                return;
            }

            [$previous, $response] = $item->get();
            if ($previous !== $fingerprint) {
                throw new UnprocessableEntityHttpException('This Idempotency-Key was already used with a different payload.');
            }

            $event->setController(static fn () => clone $response, $event->getAttributes('*'));
        } finally {
            if (!isset($this->pending[$request])) {
                $lock->release();
            }
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !isset($this->pending[$request])) {
            return;
        }

        [, $item, $fingerprint] = $this->pending[$request];
        $response = $event->getResponse();

        try {
            if ($response->isServerError() || false === $response->getContent()) {
                return;
            }

            $item->set([$fingerprint, clone $response])->expiresAfter($this->ttl);
            if (!$this->pool->save($item)) {
                $this->logger?->warning('Failed to store the response for the idempotent request.');
            }
        } catch (\Exception $e) {
            $this->logger?->warning('Failed to store the response for the idempotent request.', ['exception' => $e]);
        } finally {
            $this->releaseLock($event);
        }
    }

    public function releaseLock(KernelEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && isset($this->pending[$request])) {
            [$lock] = $this->pending[$request];
            unset($this->pending[$request]);
            $lock->release();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Resolve the scope only after controller authorization.
            KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', -11000],
            KernelEvents::RESPONSE => ['onKernelResponse', 11000],
            KernelEvents::EXCEPTION => ['releaseLock', 11000],
            KernelEvents::FINISH_REQUEST => ['releaseLock', 11000],
        ];
    }
}
