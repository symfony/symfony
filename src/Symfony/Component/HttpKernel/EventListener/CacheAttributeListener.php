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

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\ExpressionLanguage\ConstantFunctionProvider;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\TargetedCacheControl;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerAttributeEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Handles HTTP cache headers configured via the Cache attribute.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class CacheAttributeListener implements EventSubscriberInterface
{
    /**
     * Whether the public or private directive of a response was set by the controller or by a more specific attribute.
     *
     * @var \WeakMap<Response, bool>
     */
    private \WeakMap $hasPublicOrPrivateCacheControlDirective;

    /**
     * The attributes dispatched before the controller, mapped to whether they have been evaluated.
     *
     * @var \WeakMap<Cache, bool>
     */
    private \WeakMap $evaluatedAttributes;

    /**
     * The targeted fields that copy Cache-Control, for responses that the controller made private or no-store, false for the others.
     *
     * @var \WeakMap<Response, array<string, string>|false>
     */
    private \WeakMap $restrictedTargetedFields;

    public function __construct(
        private ?ExpressionLanguage $expressionLanguage = null,
    ) {
        $this->hasPublicOrPrivateCacheControlDirective = new \WeakMap();
        $this->evaluatedAttributes = new \WeakMap();
        $this->restrictedTargetedFields = new \WeakMap();
    }

    public function onKernelControllerAttribute(ControllerAttributeEvent $event): void
    {
        $cache = $event->attribute;
        $kernelEvent = $event->kernelEvent;
        $request = $event->kernelEvent->getRequest();

        if ($kernelEvent instanceof ControllerArgumentsEvent) {
            // Evaluated by evaluateAttributes() once all the attributes of the controller have been handled,
            // so that the 304 response doesn't skip an attribute declared after this one, like #[IsGranted]
            $this->evaluatedAttributes[$cache] ??= false;

            return;
        }

        if ($kernelEvent instanceof ResponseEvent) {
            // An attribute that wasn't evaluated before the controller doesn't apply,
            // e.g. when another attribute, like #[IsGranted], denied the request
            if (!($this->evaluatedAttributes[$cache] ?? false)) {
                return;
            }

            $response = $kernelEvent->getResponse();

            // http://tools.ietf.org/html/draft-ietf-httpbis-p4-conditional-12#section-3.1
            if (!\in_array($response->getStatusCode(), [200, 203, 300, 301, 302, 304, 308, 404, 410], true)) {
                return;
            }

            $this->processAttributeAfterController($cache, $response);

            return;
        }
    }

    /**
     * @internal
     */
    public function evaluateAttributes(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $variables = null;
        $notModifiedResponse = null;

        foreach ($event->getAttributes(Cache::class) as $cache) {
            if (false !== ($this->evaluatedAttributes[$cache] ?? null)) {
                continue;
            }

            if (null !== $variables ??= $this->getVariables($cache, $request, $event)) {
                $cache->variables = $variables;
            }
            $response = $this->processAttributeBeforeController($cache, $request);
            $notModifiedResponse ??= $response;
            $this->evaluatedAttributes[$cache] = true;
        }

        if (!$notModifiedResponse) {
            return;
        }

        // The failure of a recoverable attribute, like an invalid signature, was passed to the controller, which has to handle it
        if (array_any($event->getArguments(), static fn (mixed $argument): bool => $argument instanceof \Throwable)) {
            return;
        }

        $event->setController(static fn () => $notModifiedResponse, $event->getAttributes('*'));
        $event->stopPropagation();
    }

    /**
     * @internal since Symfony 8.1, use onKernelControllerAttribute() instead
     */
    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();

        /** @var Cache[] $attributes */
        if (!$attributes = $request->attributes->get('_cache') ?? $event->getAttributes(Cache::class)) {
            return;
        }

        $request->attributes->set('_cache', $attributes);
        $variables = null;

        foreach ($attributes as $cache) {
            if (null !== $variables ??= $this->getVariables($cache, $request, $event)) {
                $cache->variables = $variables;
            }

            if ($response = $this->processAttributeBeforeController($cache, $request)) {
                $event->setController(static fn () => $response, $event->getAttributes('*'));
                $event->stopPropagation();
            }
        }
    }

    /**
     * @internal since Symfony 8.1, use onKernelControllerAttribute() instead
     */
    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        /** @var Cache[] $attributes */
        if (!\is_array($attributes = $request->attributes->get('_cache'))) {
            return;
        }
        $response = $event->getResponse();

        // http://tools.ietf.org/html/draft-ietf-httpbis-p4-conditional-12#section-3.1
        if (!\in_array($response->getStatusCode(), [200, 203, 300, 301, 302, 304, 308, 404, 410], true)) {
            return;
        }

        $hasCacheControlDirective = null;

        for ($i = \count($attributes) - 1; 0 <= $i; --$i) {
            $this->processAttributeAfterController($attributes[$i], $response, $hasCacheControlDirective);
        }
    }

    public static function getSubscribedEvents(): array
    {
        if (!class_exists(ControllerAttributesListener::class, false)) {
            return [
                KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', 10],
                KernelEvents::RESPONSE => ['onKernelResponse', -10],
            ];
        }

        return [
            KernelEvents::CONTROLLER_ARGUMENTS.'.'.Cache::class => 'onKernelControllerAttribute',
            // after ControllerAttributesListener and before RequestPayloadValueResolver
            KernelEvents::CONTROLLER_ARGUMENTS => ['evaluateAttributes', -10001],
            KernelEvents::RESPONSE.'.'.Cache::class => 'onKernelControllerAttribute',
        ];
    }

    public function reset(): void
    {
    }

    private function processAttributeBeforeController(Cache $cache, Request $request): ?Response
    {
        if (!\is_bool($cache->if)) {
            if (!\is_bool($if = $this->evaluate($cache->if, $cache->variables))) {
                throw new \TypeError(\sprintf('The value of the "$if" option of the "%s" attribute must evaluate to a boolean, "%s" given.', Cache::class, get_debug_type($if)));
            }

            $cache->if = $if;
        }

        if (!$cache->if) {
            return null;
        }

        $response = null;

        if (null !== $cache->lastModified && !$cache->lastModified instanceof \DateTimeInterface) {
            $lastModified = $this->evaluate($cache->lastModified, $cache->variables);
            ($response ??= new Response())->setLastModified($lastModified);
            $cache->lastModified = $lastModified;
        }

        if (null !== $cache->etag) {
            $etag = hash('sha256', $this->evaluate($cache->etag, $cache->variables));
            ($response ??= new Response())->setEtag($etag);
            $cache->etag = $etag;
        }

        return $response?->isNotModified($request) ? $response : null;
    }

    private function processAttributeAfterController(Cache $cache, Response $response, ?callable &$hasCacheControlDirective = null): void
    {
        if (!$cache->if) {
            return;
        }

        // Check if cache-control directive was set manually in cacheControl (not auto computed)
        $hasCacheControlDirective ??= new class($response->headers) extends HeaderBag {
            public function __construct(private readonly parent $headerBag)
            {
            }

            public function __invoke(string $key): bool
            {
                return \array_key_exists($key, $this->headerBag->cacheControl);
            }
        };
        // Checked before the attributes are applied, since setSharedMaxAge() makes the response public
        $this->hasPublicOrPrivateCacheControlDirective[$response] ??= $hasCacheControlDirective('public') || $hasCacheControlDirective('private');

        // Fields like CDN-Cache-Control replace Cache-Control for the caches they target (RFC 9213).
        // They copy Cache-Control if the controller made the response private or no-store, as checked before any attribute is applied.
        $restrictedTargetedFields = $this->restrictedTargetedFields[$response] ??= ($hasCacheControlDirective('private') || $hasCacheControlDirective('no-store') ? [] : false);

        if ($cache->target) {
            foreach ((array) $cache->target as $target) {
                $cacheControl = $response->cacheControl($target);
                $name = $target.'-Cache-Control';

                // The attribute applies as usual to a field that the controller set itself
                if (false === $restrictedTargetedFields || ($response->headers->has($name) && !isset($restrictedTargetedFields[strtolower($name)]))) {
                    $this->processTargetedAttributeAfterController($cache, $cacheControl);
                } else {
                    $restrictedTargetedFields[strtolower($name)] = $name;
                }
            }

            if ($restrictedTargetedFields) {
                $this->restrictTargetedFields($response, $this->restrictedTargetedFields[$response] = $restrictedTargetedFields);
            }

            return;
        }

        if (null !== $cache->lastModified && !$response->headers->has('Last-Modified')) {
            $response->setLastModified($cache->lastModified);
        }

        if (null !== $cache->etag && !$response->headers->has('ETag')) {
            $response->setEtag($cache->etag);
        }

        if (null !== $cache->smaxage && !$hasCacheControlDirective('s-maxage')) {
            // setSharedMaxAge() would make public a response that the controller or a more specific attribute made private
            if ($hasCacheControlDirective('private')) {
                $response->headers->addCacheControlDirective('s-maxage', (string) $this->toSeconds($cache->smaxage));
            } else {
                $response->setSharedMaxAge($this->toSeconds($cache->smaxage));
            }
        }

        if ($cache->mustRevalidate) {
            $response->headers->addCacheControlDirective('must-revalidate');
        }

        if (null !== $cache->maxage && !$hasCacheControlDirective('max-age')) {
            $response->setMaxAge($this->toSeconds($cache->maxage));
        }

        if (null !== $cache->maxStale && !$hasCacheControlDirective('max-stale')) {
            $response->headers->addCacheControlDirective('max-stale', $this->toSeconds($cache->maxStale));
        }

        if (null !== $cache->staleWhileRevalidate && !$hasCacheControlDirective('stale-while-revalidate')) {
            $response->headers->addCacheControlDirective('stale-while-revalidate', $this->toSeconds($cache->staleWhileRevalidate));
        }

        if (null !== $cache->staleIfError && !$hasCacheControlDirective('stale-if-error')) {
            $response->headers->addCacheControlDirective('stale-if-error', $this->toSeconds($cache->staleIfError));
        }

        if (null !== $cache->expires && !$response->headers->has('Expires')) {
            $response->setExpires($this->toDate($cache->expires));
        }

        if ($cache->vary && !\in_array('*', $vary = $response->getVary(), true)) {
            if (\in_array('*', $cache->vary, true)) {
                $response->setVary('*');
            } elseif ($vary = array_udiff($cache->vary, $vary, 'strcasecmp')) {
                $response->setVary($vary, false);
            }
        }

        if (\is_bool($cache->public) && !$this->hasPublicOrPrivateCacheControlDirective[$response]) {
            $cache->public ? $response->setPublic() : $response->setPrivate();
            // The attributes are applied from the most specific one, which wins
            $this->hasPublicOrPrivateCacheControlDirective[$response] = true;
        }

        if (true === $cache->noStore) {
            $response->headers->addCacheControlDirective('no-store');
        }

        if (false === $cache->noStore) {
            $response->headers->removeCacheControlDirective('no-store');
        }

        if ($restrictedTargetedFields) {
            $this->restrictTargetedFields($response, $restrictedTargetedFields);
        }
    }

    /**
     * Called after each attribute, so that the fields get the final Cache-Control of the response.
     *
     * @param array<string, string> $names
     */
    private function restrictTargetedFields(Response $response, array $names): void
    {
        $cacheControl = $response->headers->get('Cache-Control');

        foreach ($names as $name) {
            $response->headers->set($name, $cacheControl);
        }
    }

    private function processTargetedAttributeAfterController(Cache $cache, TargetedCacheControl $cacheControl): void
    {
        if ($cache->mustRevalidate) {
            $cacheControl->set('must-revalidate');
        }

        if (null !== $cache->maxage && !$cacheControl->has('max-age')) {
            $cacheControl->setMaxAge($this->toSeconds($cache->maxage));
        }

        if (null !== $cache->staleWhileRevalidate && !$cacheControl->has('stale-while-revalidate')) {
            $cacheControl->setStaleWhileRevalidate($this->toSeconds($cache->staleWhileRevalidate));
        }

        if (null !== $cache->staleIfError && !$cacheControl->has('stale-if-error')) {
            $cacheControl->setStaleIfError($this->toSeconds($cache->staleIfError));
        }

        if (\is_bool($cache->public) && !$cacheControl->has('public') && !$cacheControl->has('private')) {
            $cache->public ? $cacheControl->setPublic() : $cacheControl->setPrivate();
        }

        if (null !== $cache->noStore) {
            $cacheControl->setNoStore($cache->noStore);
        }
    }

    private function getVariables(Cache $cache, Request $request, ControllerArgumentsEvent $event): ?array
    {
        if (\is_bool($cache->if) && null === $cache->lastModified && null === $cache->etag) {
            return null;
        }

        $controller = $event->getController();
        $controller = match (true) {
            \is_object($controller) && !$controller instanceof \Closure => $controller,
            \is_array($controller) && \is_object($controller[0]) => $controller[0],
            default => null,
        };

        return array_merge([
            'request' => $request,
            'args' => $arguments = $event->getNamedArguments(),
            'this' => $controller,
        ], $request->attributes->all(), $arguments);
    }

    /**
     * @param-immediately-invoked-callable $closureOrExpression
     */
    private function evaluate(string|Expression|\Closure $closureOrExpression, array $variables): mixed
    {
        if ($closureOrExpression instanceof \Closure) {
            return $closureOrExpression($variables['args'], $variables['request'], $variables['this']);
        }

        return $this->getExpressionLanguage()->evaluate($closureOrExpression, $variables);
    }

    private function getExpressionLanguage(): ExpressionLanguage
    {
        return $this->expressionLanguage ??= class_exists(ExpressionLanguage::class)
            ? new ExpressionLanguage(null, class_exists(ConstantFunctionProvider::class) ? [new ConstantFunctionProvider(['*', '*::*'])] : [])
            : throw new \LogicException('Unable to use expressions as the Symfony ExpressionLanguage component is not installed. Try running "composer require symfony/expression-language".');
    }

    private function toSeconds(int|string $time): int
    {
        if (!is_numeric($time)) {
            $now = time();
            $then = strtotime($time, $now);
            // ignore daylight saving time changes, so that "1 day" is always 86400 seconds
            $time = $then - $now + idate('Z', $then) - idate('Z', $now);
        }

        return $time;
    }

    private function toDate(string $date): \DateTimeImmutable
    {
        $parsed = date_parse($date);

        if (!$parsed['error_count'] && !isset($parsed['zone_type']) && false === $parsed['year'] && false === $parsed['month'] && false === $parsed['day']) {
            // unlike strtotime(), modify() keeps the DST offset of the current time during the repeated hour of a DST change
            return (new \DateTimeImmutable('@'.time()))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify($date);
        }

        return new \DateTimeImmutable('@'.strtotime($date, time()));
    }
}
