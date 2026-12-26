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

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Idempotent;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\StructuredField;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Replays buffered controller responses for retries of an authorized operation.
 *
 * @experimental
 */
final class IdempotencyListener implements EventSubscriberInterface
{
    /** @var \WeakMap<Request, array{LockInterface, CacheItemInterface, string, int}> */
    private \WeakMap $pending;

    /**
     * @param ServiceProviderInterface<LockFactory> $lockFactories
     */
    public function __construct(
        private readonly ServiceProviderInterface $lockFactories,
        private readonly CacheItemPoolInterface $pool,
        private readonly ?ExpressionLanguage $expressionLanguage = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->pending = new \WeakMap();
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$attribute = $event->getAttributes(Idempotent::class)[0] ?? null) {
            return;
        }

        $values = $request->headers->all('Idempotency-Key');
        if (!$values && !$attribute->required) {
            return;
        }

        if (1 !== \count($values) || null === $key = StructuredField::parseString($values[0])) {
            throw new BadRequestHttpException('The Idempotency-Key header must contain a single structured field string.');
        }

        if (!$this->lockFactories->has($attribute->factory)) {
            throw new \InvalidArgumentException(\sprintf('Lock factory "%s" does not exist. Did you forget to configure it? Available factories: "%s".', $attribute->factory, implode('", "', array_keys($this->lockFactories->getProvidedServices()))));
        }

        $scope = $attribute->key;
        if (\is_string($scope) && str_contains($scope, '{')) {
            $scope = KeyPlaceholderResolver::resolve($scope, new ControllerAttributeEvent($attribute, $event));
        } elseif (\is_string($scope = $event->evaluate($scope, $this->expressionLanguage)) || \is_int($scope) || $scope instanceof \Stringable) {
            $scope = (string) $scope;
        } else {
            throw new \TypeError(\sprintf('The value of the "$key" option of the "%s" attribute must evaluate to a string, an integer or a "Stringable" object, "%s" given.', $attribute::class, get_debug_type($scope)));
        }
        if ('' === $scope) {
            throw new \LogicException('The idempotency key scope cannot be empty.');
        }

        $id = hash('sha256', serialize([$scope, $request->getMethod(), $request->getSchemeAndHttpHost(), $request->getRequestUri(), $key]));
        $body = $request->getContent();
        if ('' === $body && ($request->request->count() || $request->files->count())) {
            throw new BadRequestHttpException('The raw request body is required to compare idempotent requests.');
        }

        $fingerprint = hash('sha256', $body);
        $lock = $this->lockFactories->get($attribute->factory)->createLock($id);
        if (!$lock->acquire()) {
            throw new ConflictHttpException('A request with this Idempotency-Key is already being processed.');
        }

        try {
            $item = $this->pool->getItem($id);
            if (!$item->isHit()) {
                // Keep the lock until kernel.view has converted the controller result into a response.
                $this->pending[$request] = [$lock, $item, $fingerprint, $attribute->ttl];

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

        [, $item, $fingerprint, $ttl] = $this->pending[$request];
        $response = $event->getResponse();

        try {
            if (false === $response->getContent()) {
                $this->logger?->warning('Cannot replay a streamed response for an idempotent request. A retry will run the controller again.');

                return;
            }

            if ($response->isServerError()) {
                return;
            }

            $item->set([$fingerprint, clone $response])->expiresAfter($ttl);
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
