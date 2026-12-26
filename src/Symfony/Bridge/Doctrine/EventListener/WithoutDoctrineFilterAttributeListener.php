<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Attribute\WithoutDoctrineFilter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Handles the WithoutDoctrineFilter attribute on controllers.
 */
final class WithoutDoctrineFilterAttributeListener implements EventSubscriberInterface, ResetInterface
{
    /**
     * The filters suspended by each request.
     *
     * @var \WeakMap<Request, list<array{FilterCollection, string}>>
     */
    private \WeakMap $suspendedFilters;

    public function __construct(
        private readonly ManagerRegistry $registry,
    ) {
        $this->suspendedFilters = new \WeakMap();
    }

    /**
     * @param ControllerAttributeEvent<WithoutDoctrineFilter, ControllerEvent> $event
     */
    public function onKernelControllerAttribute(ControllerAttributeEvent $event): void
    {
        $attribute = $event->attribute;
        $manager = $this->registry->getManager($attribute->objectManager);

        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(\sprintf('The "%s" attribute requires an instance of "%s", "%s" given.', $attribute::class, EntityManagerInterface::class, get_debug_type($manager)));
        }

        $filters = $manager->getFilters();

        if (!$filters->has($attribute->name)) {
            throw new \InvalidArgumentException(\sprintf('The Doctrine filter "%s" used in the "%s" attribute does not exist. Did you forget to configure it?', $attribute->name, $attribute::class));
        }

        // the filter can be disabled by default, or already suspended by the class attribute or by a parent request
        if (!$filters->isEnabled($attribute->name)) {
            return;
        }

        $filters->suspend($attribute->name);
        $request = $event->kernelEvent->getRequest();
        $this->suspendedFilters[$request] = [...$this->suspendedFilters[$request] ?? [], [$filters, $attribute->name]];
    }

    /**
     * Restores the filters suspended by the request, keeping the ones suspended by the other requests of the stack.
     *
     * When the response is streamed, they are suspended again while its content is sent.
     *
     * @param ControllerAttributeEvent<WithoutDoctrineFilter, ResponseEvent|ExceptionEvent|FinishRequestEvent> $event
     */
    public function restoreFilters(ControllerAttributeEvent $event): void
    {
        $request = $event->kernelEvent->getRequest();
        $filters = self::restore($this->suspendedFilters[$request] ?? []);
        unset($this->suspendedFilters[$request]);

        if (!$filters
            || !$event->kernelEvent instanceof ResponseEvent
            || !($response = $event->kernelEvent->getResponse()) instanceof StreamedResponse
            || !$callback = $response->getCallback()
        ) {
            return;
        }

        $response->setCallback(static function () use ($callback, $filters): void {
            $suspendedFilters = [];

            try {
                foreach ($filters as [$collection, $name]) {
                    if ($collection->isEnabled($name)) {
                        $collection->suspend($name);
                        $suspendedFilters[] = [$collection, $name];
                    }
                }

                $callback();
            } finally {
                self::restore($suspendedFilters);
            }
        });
    }

    public function reset(): void
    {
        $suspendedFilters = $this->suspendedFilters;
        $this->suspendedFilters = new \WeakMap();

        foreach ($suspendedFilters as $filters) {
            self::restore($filters);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER.'.'.WithoutDoctrineFilter::class => 'onKernelControllerAttribute',
            KernelEvents::RESPONSE.'.'.WithoutDoctrineFilter::class => 'restoreFilters',
            KernelEvents::EXCEPTION.'.'.WithoutDoctrineFilter::class => 'restoreFilters',
            KernelEvents::FINISH_REQUEST.'.'.WithoutDoctrineFilter::class => 'restoreFilters',
        ];
    }

    /**
     * @param list<array{FilterCollection, string}> $suspendedFilters
     *
     * @return list<array{FilterCollection, string}> The filters that were still suspended
     */
    private static function restore(array $suspendedFilters): array
    {
        $restoredFilters = [];

        foreach ($suspendedFilters as [$filters, $name]) {
            // the controller may have enabled the filter again
            if ($filters->isSuspended($name)) {
                $filters->restore($name);
                $restoredFilters[] = [$filters, $name];
            }
        }

        return $restoredFilters;
    }
}
