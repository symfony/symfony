<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Exception\InvalidCsrfTokenException;

/**
 * Handles the IsCsrfTokenValid attribute on controllers.
 */
final class IsCsrfTokenValidAttributeListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private ?ExpressionLanguage $expressionLanguage = null,
    ) {
    }

    public function onKernelControllerAttribute(ControllerAttributeEvent $event): void
    {
        $kernelEvent = $event->kernelEvent;

        if (!$kernelEvent instanceof ControllerArgumentsEvent) {
            return;
        }

        $this->processAttribute($event->attribute, $kernelEvent);
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        foreach ($event->getAttributes(IsCsrfTokenValid::class) as $attribute) {
            $this->processAttribute($attribute, $event);
        }
    }

    private function processAttribute(IsCsrfTokenValid $attribute, ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();

        if (!\is_string($id = $event->evaluate($attribute->id, $this->expressionLanguage))) {
            throw new \TypeError(\sprintf('The value of the "$id" option of the "%s" attribute must evaluate to a string, "%s" given.', IsCsrfTokenValid::class, get_debug_type($id)));
        }

        $methods = array_map('strtoupper', (array) $attribute->methods);

        if ($methods && !\in_array($request->getMethod(), $methods, true)) {
            return;
        }

        $tokenValue = $this->getTokenValue($request, $attribute->tokenSource, $attribute->tokenKey);
        if (
            null === $tokenValue
            || !$this->csrfTokenManager->isTokenValid(new CsrfToken($id, $tokenValue))
        ) {
            throw new InvalidCsrfTokenException();
        }
    }

    public static function getSubscribedEvents(): array
    {
        if (!class_exists(ControllerAttributesListener::class, false)) {
            return [KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', 25]];
        }

        return [
            KernelEvents::CONTROLLER_ARGUMENTS.'.'.IsCsrfTokenValid::class => 'onKernelControllerAttribute',
        ];
    }

    private function getTokenValue(Request $request, int $tokenSource, string $tokenKey): ?string
    {
        $sources = [
            IsCsrfTokenValid::SOURCE_PAYLOAD => static fn (): string|int|float|bool|null => $request->getPayload()->get($tokenKey),
            IsCsrfTokenValid::SOURCE_QUERY => static fn () => $request->query->get($tokenKey),
            IsCsrfTokenValid::SOURCE_HEADER => static fn () => $request->headers->get($tokenKey),
        ];

        foreach ($sources as $source => $getter) {
            if (!($tokenSource & $source)) {
                continue;
            }

            if (null !== $token = $getter()) {
                return $token;
            }
        }

        return null;
    }
}
