<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * This code is partially based on the Rack-Cache library by Ryan Tomayko,
 * which is released under the MIT license.
 * (based on commit 02d2b48d75bcb63cf1c0c7149c077ad256542801)
 */

namespace Symfony\Component\HttpKernel\HttpCache;

use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * Cache provides HTTP caching.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class HttpCache implements HttpKernelInterface, TerminableInterface
{
    public const BODY_EVAL_BOUNDARY_LENGTH = 24;

    private Request $request;
    private ?ResponseCacheStrategyInterface $surrogateCacheStrategy = null;
    private array $options = [];
    private array $traces = [];
    private ?Request $forwardedRequest = null;
    private ?Request $backendRequest = null;

    /**
     * @var array<string, int> The status code received from the backend, by trace key
     */
    private array $forwardedStatuses = [];

    /**
     * Constructor.
     *
     * The available options are:
     *
     *   * debug                  If true, exceptions are thrown when things go wrong. Otherwise, the cache
     *                            will try to carry on and deliver a meaningful response.
     *
     *   * trace_level            May be one of 'none', 'short' and 'full'. For 'short', a concise trace of the
     *                            main request will be added as an HTTP header. 'full' will add traces for all
     *                            requests (including ESI subrequests). (default: 'full' if in debug; 'none' otherwise)
     *
     *   * trace_header           Header name to use for traces. (default: X-Symfony-Cache)
     *
     *   * cache_status           Enables the RFC 9211 "Cache-Status" response header and names this cache in it,
     *                            e.g. "Symfony" reports "Cache-Status: Symfony; hit; ttl=60". The member is
     *                            appended to any "Cache-Status" header received from the backend.
     *                            No header is added when null. (default: null)
     *
     *   * default_ttl            The number of seconds that a cache entry should be considered
     *                            fresh when no explicit freshness information is provided in
     *                            a response. Explicit Cache-Control or Expires headers
     *                            override this value. (default: 0)
     *
     *   * private_headers        Set of request headers that trigger "private" cache-control behavior
     *                            on responses that don't explicitly state whether the response is
     *                            public or private via a Cache-Control directive. (default: Authorization and Cookie)
     *
     *   * skip_response_headers  Set of response headers that are never cached even if a response is cacheable (public).
     *                            (default: Set-Cookie)
     *
     *   * allow_reload           Specifies whether the client can force a cache reload by including a
     *                            Cache-Control "no-cache" directive in the request. Set it to ``true``
     *                            for compliance with RFC 2616. (default: false)
     *
     *   * allow_revalidate       Specifies whether the client can force a cache revalidate by including
     *                            a Cache-Control "max-age=0" directive in the request. Set it to ``true``
     *                            for compliance with RFC 2616. (default: false)
     *
     *   * stale_while_revalidate Specifies the default number of seconds (the granularity is the second as the
     *                            Response TTL precision is a second) during which the cache can immediately return
     *                            a stale response while it revalidates it in the background (default: 2).
     *                            This setting is overridden by the stale-while-revalidate HTTP Cache-Control
     *                            extension (see RFC 5861).
     *
     *   * stale_if_error         Specifies the default number of seconds (the granularity is the second) during which
     *                            the cache can serve a stale response when an error is encountered (default: 60).
     *                            This setting is overridden by the stale-if-error HTTP Cache-Control extension
     *                            (see RFC 5861).
     */
    public function __construct(
        private HttpKernelInterface $kernel,
        private StoreInterface $store,
        private ?SurrogateInterface $surrogate = null,
        array $options = [],
    ) {
        // needed in case there is a fatal error because the backend is too slow to respond
        $pid = getmypid();
        register_shutdown_function(static function () use ($store, $pid) {
            if ($pid === getmypid()) {
                $store->cleanup();
            }
        });

        $this->options = array_merge([
            'debug' => false,
            'default_ttl' => 0,
            'private_headers' => ['Authorization', 'Cookie'],
            'skip_response_headers' => ['Set-Cookie'],
            'allow_reload' => false,
            'allow_revalidate' => false,
            'stale_while_revalidate' => 2,
            'stale_if_error' => 60,
            'trace_level' => 'none',
            'trace_header' => 'X-Symfony-Cache',
            'cache_status' => null,
        ], $options);

        if (!isset($options['trace_level'])) {
            $this->options['trace_level'] = $this->options['debug'] ? 'full' : 'none';
        }
    }

    /**
     * Gets the current store.
     */
    public function getStore(): StoreInterface
    {
        return $this->store;
    }

    /**
     * Returns an array of events that took place during processing of the last request.
     */
    public function getTraces(): array
    {
        return $this->traces;
    }

    private function addTraces(Response $response): void
    {
        $traceString = null;

        if ('full' === $this->options['trace_level']) {
            $traceString = $this->getLog();
        }

        if ('short' === $this->options['trace_level'] && $masterId = array_key_first($this->traces)) {
            $traceString = implode('/', $this->traces[$masterId]);
        }

        if (null !== $traceString) {
            $response->headers->add([$this->options['trace_header'] => $traceString]);
        }
    }

    /**
     * Returns a log message for the events of the last request processing.
     */
    public function getLog(): string
    {
        $log = [];
        foreach ($this->traces as $request => $traces) {
            $log[] = \sprintf('%s: %s', $request, implode(', ', $traces));
        }

        return implode('; ', $log);
    }

    /**
     * Gets the Request instance associated with the main request.
     */
    public function getRequest(): Request
    {
        return $this->request;
    }

    /**
     * Gets the Kernel instance.
     */
    public function getKernel(): HttpKernelInterface
    {
        return $this->kernel;
    }

    /**
     * Gets the Surrogate instance.
     *
     * @throws \LogicException
     */
    public function getSurrogate(): SurrogateInterface
    {
        return $this->surrogate;
    }

    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        // FIXME: catch exceptions and implement a 500 error page here? -> in Varnish, there is a built-in error page mechanism
        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            $this->traces = [];
            $this->forwardedStatuses = [];
            $this->forwardedRequest = null;
            $this->backendRequest = null;
            // Keep a clone of the original request for surrogates so they can access it.
            // We must clone here to get a separate instance because the application will modify the request during
            // the application flow (we know it always does because we do ourselves by setting REMOTE_ADDR to 127.0.0.1
            // and adding the X-Forwarded-For header, see HttpCache::forward()).
            $this->request = clone $request;
            if (null !== $this->surrogate) {
                $this->surrogateCacheStrategy = $this->surrogate->createCacheStrategy();
            }
        }

        $this->traces[$this->getTraceKey($request)] = [];

        if (!$request->isMethodSafe()) {
            $response = $this->invalidate($request, $catch);
        } elseif ($request->headers->has('expect') || !$request->isMethodCacheable()) {
            $response = $this->pass($request, $catch);
        } elseif ('QUERY' === $request->getMethod() && !$this->store instanceof Store) {
            // the body must be part of the cache key, and StoreInterface doesn't require it from other stores
            $response = $this->pass($request, $catch);
        } elseif ('QUERY' === $request->getMethod() && '' === $request->getContent() && ($request->request->count() || $request->files->count())) {
            // PHP parsed the body, like a multipart/form-data one, and left no raw content to build the cache key from
            $response = $this->pass($request, $catch);
        } elseif ($this->options['allow_reload'] && $request->isNoCache()) {
            /*
                If allow_reload is configured and the client requests "Cache-Control: no-cache",
                reload the cache by fetching a fresh response and caching it (if possible).
            */
            $this->record($request, 'reload');
            $response = $this->fetch($request, $catch);
        } else {
            $response = null;
            do {
                try {
                    $response = $this->lookup($request, $catch);
                } catch (CacheWasLockedException) {
                }
            } while (null === $response);
        }

        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            // Expose the request actually handled by the backend (a sub-request on a cache miss)
            // to kernel.terminate listeners, as would happen behind a real reverse proxy.
            $this->backendRequest = $this->forwardedRequest ?? $request;
        }

        $this->restoreResponseBody($request, $response);

        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            $this->addTraces($response);
            $this->addCacheStatus($request, $response);
        }

        if (null !== $this->surrogate) {
            if (HttpKernelInterface::MAIN_REQUEST === $type) {
                $this->surrogateCacheStrategy->update($response);
            } else {
                $this->surrogateCacheStrategy->add($response);
            }
        }

        $response->prepare($request);

        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            $response->isNotModified($request);
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        // Do not call any listeners in case of a cache hit.
        // This ensures identical behavior as if you had a separate
        // reverse caching proxy such as Varnish and the like.
        if (\in_array('fresh', $this->traces[$this->getTraceKey($request)] ?? [], true)) {
            return;
        }

        if ($this->getKernel() instanceof TerminableInterface) {
            $this->getKernel()->terminate($this->backendRequest ?? $request, $response);
        }
    }

    /**
     * Forwards the Request to the backend without storing the Response in the cache.
     *
     * @param bool $catch Whether to process exceptions
     */
    protected function pass(Request $request, bool $catch = false): Response
    {
        $this->record($request, 'pass');

        return $this->forward($request, $catch);
    }

    /**
     * Invalidates non-safe methods (like POST, PUT, and DELETE).
     *
     * @param bool $catch Whether to process exceptions
     *
     * @throws \Exception
     *
     * @see RFC2616 13.10
     */
    protected function invalidate(Request $request, bool $catch = false): Response
    {
        $response = $this->pass($request, $catch);

        // invalidate only when the response is successful
        if ($response->isSuccessful() || $response->isRedirect()) {
            try {
                $this->store->invalidate($request);

                $server = $request->server->all();

                // Request::create() derives headers from $server, so headers set on the request must be copied there
                foreach ($request->headers->all() as $key => $value) {
                    $key = strtoupper(str_replace('-', '_', $key));

                    if (\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                        $server[$key] = implode(', ', $value);
                    } else {
                        $server['HTTP_'.$key] = implode(', ', $value);
                    }
                }

                // As per the RFC, invalidate Location and Content-Location URLs if present and of the same origin
                foreach (['Location', 'Content-Location'] as $header) {
                    if (($uri = $response->headers->get($header)) && $this->isSameOrigin($request, $uri)) {
                        $subRequest = Request::create($uri, 'get', [], [], [], $server);

                        $this->store->invalidate($subRequest);
                    }
                }

                $this->record($request, 'invalidate');
            } catch (\Exception $e) {
                $this->record($request, 'invalidate-failed');

                if ($this->options['debug']) {
                    throw $e;
                }
            }
        }

        return $response;
    }

    /**
     * Lookups a Response from the cache for the given Request.
     *
     * When a matching cache entry is found and is fresh, it uses it as the
     * response without forwarding any request to the backend. When a matching
     * cache entry is found but is stale, it attempts to "validate" the entry with
     * the backend using conditional GET. When no matching cache entry is found,
     * it triggers "miss" processing.
     *
     * @param bool $catch Whether to process exceptions
     *
     * @throws \Exception
     */
    protected function lookup(Request $request, bool $catch = false): Response
    {
        try {
            $entry = $this->store->lookup($request);
        } catch (\Exception $e) {
            $this->record($request, 'lookup-failed');

            // Request throws on an invalid host or conflicting forwarded headers only once,
            // so passing the request on would hide the error from the application
            if ($this->options['debug'] || $e instanceof RequestExceptionInterface) {
                throw $e;
            }

            return $this->pass($request, $catch);
        }

        if (null === $entry) {
            $this->record($request, 'miss');

            return $this->fetch($request, $catch);
        }

        if (!$this->isFreshEnough($request, $entry)) {
            $this->record($request, 'stale');

            try {
                return $this->validate($request, $entry, $catch);
            } finally {
                // release the lock taken by isFreshEnough(), even when nothing was stored
                $this->store->unlock($request);
            }
        }

        if ($entry->headers->hasCacheControlDirective('no-cache')) {
            return $this->validate($request, $entry, $catch);
        }

        $this->record($request, 'fresh');

        $entry->headers->set('Age', $entry->getAge());

        return $entry;
    }

    /**
     * Validates that a cache entry is fresh.
     *
     * The original request is used as a template for a conditional
     * GET request with the backend.
     *
     * @param bool $catch Whether to process exceptions
     */
    protected function validate(Request $request, Response $entry, bool $catch = false): Response
    {
        $subRequest = clone $request;

        // send no head requests because we want content
        if ('HEAD' === $request->getMethod()) {
            $subRequest->setMethod('GET');
        }

        // Send our cached validators only: a 304 for the ones of the client
        // would not tell whether the cache entry is still valid
        $subRequest->headers->remove('If-Modified-Since');
        $subRequest->headers->remove('If-None-Match');

        // add our cached last-modified validator
        if ($entry->headers->has('Last-Modified')) {
            $subRequest->headers->set('If-Modified-Since', $entry->headers->get('Last-Modified'));
        }

        // add our cached etag validator
        if ($entry->getEtag()) {
            $subRequest->headers->set('If-None-Match', $entry->getEtag());
        }

        $response = $this->forward($subRequest, $catch, $entry);

        if (304 == $response->getStatusCode()) {
            $this->record($request, 'valid');

            $entry = clone $entry;
            $entry->headers->remove('Date');

            foreach (['Date', 'Expires', 'Cache-Control', 'ETag', 'Last-Modified'] as $name) {
                if ($response->headers->has($name)) {
                    $entry->headers->set($name, $response->headers->get($name));
                }
            }

            // the cached body can still depend on the headers that the 304 doesn't list
            if ($vary = array_udiff($response->getVary(), $entry->getVary(), 'strcasecmp')) {
                $entry->setVary(implode(', ', $vary), false);
            }

            $response = $entry;
        } else {
            $this->record($request, 'invalid');
        }

        if ($response->isCacheable()) {
            $this->store($request, $response);
        }

        return $response;
    }

    /**
     * Unconditionally fetches a fresh response from the backend and
     * stores it in the cache if is cacheable.
     *
     * @param bool $catch Whether to process exceptions
     */
    protected function fetch(Request $request, bool $catch = false): Response
    {
        $subRequest = clone $request;

        // send no head requests because we want content
        if ('HEAD' === $request->getMethod()) {
            $subRequest->setMethod('GET');
        }

        // avoid that the backend sends no content
        $subRequest->headers->remove('If-Modified-Since');
        $subRequest->headers->remove('If-None-Match');

        $response = $this->forward($subRequest, $catch);

        if ($response->isCacheable()) {
            $this->store($request, $response);
        }

        return $response;
    }

    /**
     * Forwards the Request to the backend and returns the Response.
     *
     * All backend requests (cache passes, fetches, cache validations)
     * run through this method.
     *
     * @param bool          $catch Whether to catch exceptions or not
     * @param Response|null $entry A Response instance (the stale entry if present, null otherwise)
     */
    protected function forward(Request $request, bool $catch = false, ?Response $entry = null): Response
    {
        $this->surrogate?->addSurrogateCapability($request);

        // always a "master" request (as the real master request can be in cache)
        $response = SubRequestHandler::handle($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $catch);
        $this->forwardedRequest = $request;
        $this->forwardedStatuses[$this->getTraceKey($request)] = $response->getStatusCode();

        // These headers drive how the body is restored before sending the response.
        // Only the store and the surrogate may set them, never the backend.
        $response->headers->remove('X-Body-File');
        $response->headers->remove('X-Body-Eval');
        $response->headers->remove('X-Content-Digest');

        /*
         * Support stale-if-error given on Responses or as a config option.
         * RFC 7234 summarizes in Section 4.2.4 (but also mentions with the individual
         * Cache-Control directives) that
         *
         *      A cache MUST NOT generate a stale response if it is prohibited by an
         *      explicit in-protocol directive (e.g., by a "no-store" or "no-cache"
         *      cache directive, a "must-revalidate" cache-response-directive, or an
         *      applicable "s-maxage" or "proxy-revalidate" cache-response-directive;
         *      see Section 5.2.2).
         *
         * https://tools.ietf.org/html/rfc7234#section-4.2.4
         *
         * We deviate from this in one detail, namely that we *do* serve entries in the
         * stale-if-error case even if they have a `s-maxage` Cache-Control directive.
         */
        if (null !== $entry
            && \in_array($response->getStatusCode(), [500, 502, 503, 504], true)
            && !$entry->headers->hasCacheControlDirective('no-cache')
            && !$entry->mustRevalidate()
        ) {
            if (null === $age = $entry->headers->getCacheControlDirective('stale-if-error')) {
                $age = $this->options['stale_if_error'];
            }

            /*
             * stale-if-error gives the (extra) time that the Response may be used *after* it has become stale.
             * So we compare the time the $entry has been sitting in the cache already with the
             * time it was fresh plus the allowed grace period.
             */
            if ($entry->getAge() <= $entry->getMaxAge() + $age) {
                $this->record($request, 'stale-if-error');

                return $entry;
            }
        }

        /*
            RFC 7231 Sect. 7.1.1.2 says that a server that does not have a reasonably accurate
            clock MUST NOT send a "Date" header, although it MUST send one in most other cases
            except for 1xx or 5xx responses where it MAY do so.

            Anyway, a client that received a message without a "Date" header MUST add it.
        */
        if (!$response->headers->has('Date')) {
            $response->setDate(\DateTimeImmutable::createFromTimestamp(time()));
        }

        $this->processResponseBody($request, $response);

        if ($this->isPrivateRequest($request) && !$response->headers->hasCacheControlDirective('public')) {
            $response->setPrivate();
        } elseif ($this->options['default_ttl'] > 0 && null === $response->getTtl() && !$response->headers->getCacheControlDirective('must-revalidate') && !$this->isExplicitlyPrivate($response)
            // RFC 9111, section 4.2.2: only explicitly public responses and the status codes of RFC 9110, section 15.1 may get a heuristic freshness
            // A 304 freshens the stored response, so the status code of that response is the one that counts
            && ($response->headers->hasCacheControlDirective('public') || \in_array(null !== $entry && 304 === $response->getStatusCode() ? $entry->getStatusCode() : $response->getStatusCode(), [200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501], true))
        ) {
            $response->setTtl($this->options['default_ttl']);
        }

        return $response;
    }

    /**
     * Checks whether the cache entry is "fresh enough" to satisfy the Request.
     */
    protected function isFreshEnough(Request $request, Response $entry): bool
    {
        if (!$entry->isFresh()) {
            return $this->lock($request, $entry);
        }

        if ($this->options['allow_revalidate'] && null !== $maxAge = $request->headers->getCacheControlDirective('max-age')) {
            return $maxAge > 0 && $maxAge >= $entry->getAge();
        }

        return true;
    }

    /**
     * Locks a Request during the call to the backend.
     *
     * @return bool true if the cache entry can be returned even if it is staled, false otherwise
     */
    protected function lock(Request $request, Response $entry): bool
    {
        // try to acquire a lock to call the backend
        $lock = $this->store->lock($request);

        if (true === $lock) {
            // we have the lock, call the backend
            return false;
        }

        // there is already another process calling the backend

        // May we serve a stale response?
        if ($this->mayServeStaleWhileRevalidate($entry)) {
            $this->record($request, 'stale-while-revalidate');

            return true;
        }

        $this->record($request, 'waiting');

        // wait for the lock to be released
        if ($this->waitForLock($request)) {
            throw new CacheWasLockedException(); // unwind back to handle(), try again
        }

        // a no-cache entry must be validated anyway, call the backend
        if ($entry->headers->hasCacheControlDirective('no-cache')) {
            return false;
        }

        // backend is slow as hell, send a 503 response (to avoid the dog pile effect)
        $entry->setStatusCode(503);
        if (!$entry->headers->has('X-Body-File') && !$entry->headers->has('X-Body-Eval')) {
            $entry->setContent('503 Service Unavailable');
        }
        $entry->headers->set('Retry-After', 10);

        return true;
    }

    /**
     * Writes the Response to the cache.
     *
     * @throws \Exception
     */
    protected function store(Request $request, Response $response): void
    {
        try {
            $restoreHeaders = [];
            foreach ($this->options['skip_response_headers'] as $header) {
                if (!$response->headers->has($header)) {
                    continue;
                }

                $restoreHeaders[$header] = $response->headers->all($header);
                $response->headers->remove($header);
            }

            $this->store->write($request, $response);

            // A response that cannot provide its content, like StreamedResponse, is stored only if the store gave it a content digest
            if (false !== $response->getContent() || $response->headers->has('X-Content-Digest')) {
                $this->record($request, 'store');

                $response->headers->set('Age', $response->getAge());
            }
        } catch (\Exception $e) {
            $this->record($request, 'store-failed');

            if ($this->options['debug']) {
                throw $e;
            }
        } finally {
            foreach ($restoreHeaders as $header => $values) {
                $response->headers->set($header, $values);
            }
        }

        // now that the response is cached, release the lock
        $this->store->unlock($request);
    }

    /**
     * Restores the Response body.
     */
    private function restoreResponseBody(Request $request, Response $response): void
    {
        if ($response->headers->has('X-Body-Eval')) {
            \assert(self::BODY_EVAL_BOUNDARY_LENGTH === 24);

            $level = ob_get_level();
            ob_start();

            try {
                $content = $response->getContent();
                $boundary = substr($content, 0, 24);
                $j = strpos($content, $boundary, 24);
                echo substr($content, 24, $j - 24);
                $i = $j + 24;

                while (false !== $j = strpos($content, $boundary, $i)) {
                    [$uri, $alt, $ignoreErrors, $part] = explode("\n", substr($content, $i, $j - $i), 4);
                    $i = $j + 24;

                    echo $this->surrogate->handle($this, $uri, $alt, $ignoreErrors);
                    echo $part;
                }
            } catch (\Throwable $e) {
                Response::closeOutputBuffers($level, false);

                throw $e;
            }

            $response->setContent(ob_get_clean());
            $response->headers->remove('X-Body-Eval');
            if (!$response->headers->has('Transfer-Encoding')) {
                $response->headers->set('Content-Length', \strlen($response->getContent()));
            }
        } elseif ($response->headers->has('X-Body-File')) {
            // Response does not include possibly dynamic content (ESI, SSI), so we need
            // not handle the content for HEAD requests
            if (!$request->isMethod('HEAD')) {
                $response->setContent(file_get_contents($response->headers->get('X-Body-File')));
            }
        } else {
            return;
        }

        $response->headers->remove('X-Body-File');
    }

    protected function processResponseBody(Request $request, Response $response): void
    {
        if ($this->surrogate?->needsParsing($response)) {
            $this->surrogate->process($request, $response);
        } elseif (str_contains($response->headers->get('Surrogate-Control', ''), 'content=')) {
            // the tags of another surrogate are only rendered for the requests that declare its capability
            $response->setVary('Surrogate-Capability', false);
        }
    }

    /**
     * Checks if the Request includes authorization or other sensitive information
     * that should cause the Response to be considered private by default.
     */
    private function isPrivateRequest(Request $request): bool
    {
        foreach ($this->options['private_headers'] as $key) {
            $key = strtolower(str_replace('HTTP_', '', $key));

            if ('cookie' === $key) {
                if ($request->cookies->all()) {
                    return true;
                }
            } elseif ($request->headers->has($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if the Response was marked as private, as opposed to the "private"
     * directive that ResponseHeaderBag adds when no other directive says so.
     */
    private function isExplicitlyPrivate(Response $response): bool
    {
        return \Closure::bind(fn (): bool => isset($this->cacheControl['private']), $response->headers, HeaderBag::class)();
    }

    /**
     * Records that an event took place.
     */
    private function record(Request $request, string $event): void
    {
        $this->traces[$this->getTraceKey($request)][] = $event;
    }

    /**
     * Calculates the key we use in the "trace" array for a given request.
     */
    private function getTraceKey(Request $request): string
    {
        $path = $request->getPathInfo();
        if ($qs = $request->getQueryString()) {
            $path .= '?'.$qs;
        }

        try {
            return $request->getMethod().' '.$path;
        } catch (SuspiciousOperationException) {
            return '_BAD_METHOD_ '.$path;
        }
    }

    /**
     * Checks whether the given (cached) response may be served as "stale" when a revalidation
     * is currently in progress.
     */
    private function mayServeStaleWhileRevalidate(Response $entry): bool
    {
        if ($entry->mustRevalidate()) {
            return false;
        }

        $timeout = $entry->headers->getCacheControlDirective('stale-while-revalidate');
        $timeout ??= $this->options['stale_while_revalidate'];

        $age = $entry->getAge();
        $maxAge = $entry->getMaxAge() ?? 0;
        $ttl = $maxAge - $age;

        return abs($ttl) < $timeout;
    }

    /**
     * Waits for the store to release a locked entry.
     */
    private function waitForLock(Request $request): bool
    {
        $wait = 0;
        while ($this->store->isLocked($request) && $wait < 100) {
            usleep(50000);
            ++$wait;
        }

        return $wait < 100;
    }

    /**
     * Reports how the main request was handled in the RFC 9211 "Cache-Status" response header.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9211.html
     */
    private function addCacheStatus(Request $request, Response $response): void
    {
        if (null === $cache = $this->options['cache_status']) {
            return;
        }

        $key = $this->getTraceKey($request);
        $traces = $this->traces[$key] ?? [];
        $has = static fn (string $event): bool => \in_array($event, $traces, true);

        // the cache builds this response on its own when the backend stays locked, the RFC asks not to report those
        if ($has('waiting') && 503 === $response->getStatusCode()) {
            return;
        }

        if ($has('fresh') || $has('stale-while-revalidate')) {
            $params = ['hit'];

            if (null !== $maxAge = $response->getMaxAge()) {
                $params[] = 'ttl='.($maxAge - $response->getAge());
            }
        } else {
            if ($has('pass')) {
                $params = [$request->isMethodCacheable() ? 'fwd=bypass' : 'fwd=method'];
            } elseif ($has('reload')) {
                $params = ['fwd=request'];
            } elseif ($has('valid') || $has('invalid') || $has('stale-if-error')) {
                $params = ['fwd=stale'];
            } elseif ($has('miss')) {
                $params = ['fwd=miss'];
            } else {
                return;
            }

            $forwardedKey = $key;

            if ('HEAD' === $request->getMethod()) {
                // fetch() and validate() send HEAD requests to the backend as GET
                $forwardedRequest = clone $request;
                $forwardedRequest->setMethod('GET');
                $forwardedKey = $this->getTraceKey($forwardedRequest);
            }

            if (isset($this->forwardedStatuses[$forwardedKey]) && $this->forwardedStatuses[$forwardedKey] !== $response->getStatusCode()) {
                $params[] = 'fwd-status='.$this->forwardedStatuses[$forwardedKey];
            }

            if ($has('store')) {
                $params[] = 'stored';
            }
        }

        if (!preg_match('{^[a-zA-Z*][-a-zA-Z0-9:/!#$%&\'*+.^_`|~]*+$}', $cache)) {
            $cache = '"'.addcslashes($cache, '"\\').'"';
        }

        // the RFC asks each cache to append its own member, keeping the ones added closer to the origin
        $response->headers->set('Cache-Status', $cache.'; '.implode('; ', $params), false);
    }

    /**
     * RFC 9111, section 4.4: a URI of another origin than the request must not be invalidated.
     */
    private function isSameOrigin(Request $request, string $uri): bool
    {
        if (!\is_string($host = parse_url($uri, \PHP_URL_HOST))) {
            return true;
        }

        $scheme = strtolower(parse_url($uri, \PHP_URL_SCHEME) ?? $request->getScheme());
        $port = parse_url($uri, \PHP_URL_PORT) ?? ('https' === $scheme ? 443 : 80);

        return strtolower($host) === $request->getHost() && $scheme === $request->getScheme() && $port === (int) $request->getPort();
    }
}
