<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Bridge\HttpKernel;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Idempotency\Exception\IdempotencyConflictException;
use Symfony\Component\Idempotency\Exception\OperationInProgressException;
use Symfony\Component\Idempotency\Exception\UnknownOutcomeException;
use Symfony\Component\Idempotency\IdempotencyInterface;
use Symfony\Component\Idempotency\IdempotencyKey;

/**
 * @experimental
 */
#[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -11000)]
final class IdempotencyListener
{
    /**
     * @param \Closure(Request, string, string): IdempotencyKey $resolveKey  Receives the request, operation and client key after authorization
     * @param \Closure(Request): string                         $fingerprint
     */
    public function __construct(
        private readonly IdempotencyInterface $idempotency,
        private readonly \Closure $resolveKey,
        private readonly \Closure $fingerprint,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest() || !$attribute = $event->getAttributes(Idempotent::class)[0] ?? null) {
            return;
        }

        $request = $event->getRequest();
        $values = $request->headers->all('Idempotency-Key');
        if (1 !== \count($values) || '' === trim($values[0]) || \strlen($values[0]) > 255) {
            throw new BadRequestHttpException('A single Idempotency-Key of up to 255 bytes is required.');
        }

        $key = ($this->resolveKey)($request, $attribute->operation, $values[0]);
        $fingerprint = ($this->fingerprint)($request);
        $controller = $event->getController();

        $event->setController(function (...$arguments) use ($key, $fingerprint, $controller): JsonResponse {
            try {
                $result = $this->idempotency->execute($key, static fn (): array => $controller(...$arguments), $fingerprint);
            } catch (IdempotencyConflictException|OperationInProgressException|UnknownOutcomeException $e) {
                throw new ConflictHttpException($e->getMessage(), $e);
            }

            return new JsonResponse($result);
        }, $event->getAttributes('*'));
    }
}
