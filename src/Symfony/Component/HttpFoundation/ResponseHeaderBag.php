<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

/**
 * ResponseHeaderBag is a container for Response HTTP headers.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ResponseHeaderBag extends HeaderBag
{
    public const COOKIES_FLAT = 'flat';
    public const COOKIES_ARRAY = 'array';

    public const DISPOSITION_ATTACHMENT = 'attachment';
    public const DISPOSITION_INLINE = 'inline';

    private const LOWERCASE_TOKEN_CHARS = '!#$%&\'*-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz';
    private const TOKEN_CHARS = self::LOWERCASE_TOKEN_CHARS.'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const DEFAULT_CACHE_CONTROL = [
        'no-cache, private' => ['no-cache' => true, 'private' => true],
        'private, must-revalidate' => ['private' => true, 'must-revalidate' => true],
    ];

    protected array $computedCacheControl = [];
    protected array $cookies = [];
    protected array $headerNames = [];

    /**
     * The last sorted directives made of tokens only, and their header.
     */
    private array $tokenCacheControl = [[], ''];

    /**
     * The Date header value for the current second, as [timestamp, value].
     *
     * @var array{int, string}
     */
    private static array $dateHeader = [0, ''];

    public function __construct(array $headers = [])
    {
        parent::__construct($headers);

        $this->initDefaults();
    }

    /**
     * Returns the headers, with original capitalizations.
     */
    public function allPreserveCase(): array
    {
        $headers = [];
        foreach ($this->all() as $name => $value) {
            $headers[$this->headerNames[$name] ?? $name] = $value;
        }

        return $headers;
    }

    public function allPreserveCaseWithoutCookies(): array
    {
        // Subclasses may override all() or getCookies().
        if (self::class !== static::class) {
            $headers = $this->allPreserveCase();
            if (isset($this->headerNames['set-cookie'])) {
                unset($headers[$this->headerNames['set-cookie']]);
            }

            return $headers;
        }

        // Cookies are not stored in $this->headers, so they don't need to be
        // stringified by all() only to be removed from the result again.
        $headers = [];
        foreach ($this->headers as $name => $value) {
            $headers[$this->headerNames[$name] ?? $name] = $value;
        }

        return $headers;
    }

    public function replace(array $headers = []): void
    {
        $this->headerNames = [];
        $this->cookies = [];
        $this->computedCacheControl = [];

        parent::replace($headers);

        $this->initDefaults();
    }

    public function all(?string $key = null): array
    {
        $headers = parent::all();

        if (null !== $key) {
            $key = strtr($key, self::UPPER, self::LOWER);

            return 'set-cookie' !== $key ? $headers[$key] ?? [] : \array_map('strval', $this->getCookies());
        }

        foreach ($this->getCookies() as $cookie) {
            $headers['set-cookie'][] = (string) $cookie;
        }

        return $headers;
    }

    public function has(string $key): bool
    {
        // Subclasses may override all() or getCookies().
        if (self::class !== static::class) {
            return parent::has($key);
        }

        $key = strtr($key, self::UPPER, self::LOWER);

        return 'set-cookie' === $key ? (bool) $this->cookies : isset($this->headers[$key]);
    }

    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        $uniqueKey = strtr($key, self::UPPER, self::LOWER);

        if ('set-cookie' === $uniqueKey) {
            if ($replace) {
                $this->cookies = [];
            }
            foreach ((array) $values as $cookie) {
                $this->setCookie(Cookie::fromString($cookie));
            }
            $this->headerNames[$uniqueKey] = $key;

            return;
        }

        $this->headerNames[$uniqueKey] = $key;

        parent::set($key, $values, $replace);

        // ensure the cache-control header has sensible defaults
        if (\in_array($uniqueKey, ['cache-control', 'etag', 'last-modified', 'expires'], true) && '' !== $computed = $this->computeCacheControlValue()) {
            // parent::set() already parsed the header if it holds the computed value
            $this->computedCacheControl = 'cache-control' === $uniqueKey && [$computed] === $this->headers['cache-control'] ? $this->cacheControl : $this->parseCacheControl($computed);
            $this->headers['cache-control'] = [$computed];
            $this->headerNames['cache-control'] = 'Cache-Control';
        }
    }

    public function remove(string $key): void
    {
        $uniqueKey = strtr($key, self::UPPER, self::LOWER);
        unset($this->headerNames[$uniqueKey]);

        if ('set-cookie' === $uniqueKey) {
            $this->cookies = [];

            return;
        }

        parent::remove($key);

        if ('cache-control' === $uniqueKey) {
            $this->computedCacheControl = [];
        }

        if ('date' === $uniqueKey) {
            $this->initDate();
        }
    }

    public function hasCacheControlDirective(string $key): bool
    {
        return \array_key_exists($key, $this->computedCacheControl);
    }

    public function getCacheControlDirective(string $key): bool|string|null
    {
        return $this->computedCacheControl[$key] ?? null;
    }

    public function setCookie(Cookie $cookie): void
    {
        $this->cookies[$cookie->getDomain() ?? ''][$cookie->getPath()][$cookie->getName()] = $cookie;
        $this->headerNames['set-cookie'] = 'Set-Cookie';
    }

    /**
     * Removes a cookie from the array, but does not unset it in the browser.
     */
    public function removeCookie(string $name, ?string $path = '/', ?string $domain = null): void
    {
        $path ??= '/';

        unset($this->cookies[$domain ?? ''][$path][$name]);

        if (empty($this->cookies[$domain ?? ''][$path])) {
            unset($this->cookies[$domain ?? ''][$path]);

            if (empty($this->cookies[$domain ?? ''])) {
                unset($this->cookies[$domain ?? '']);
            }
        }

        if (!$this->cookies) {
            unset($this->headerNames['set-cookie']);
        }
    }

    /**
     * Returns an array with all cookies.
     *
     * @return ($format is self::COOKIES_ARRAY ? array<array<array<Cookie>>> : list<Cookie>)
     *
     * @throws \InvalidArgumentException When the $format is invalid
     */
    public function getCookies(string $format = self::COOKIES_FLAT): array
    {
        if (!\in_array($format, [self::COOKIES_FLAT, self::COOKIES_ARRAY], true)) {
            throw new \InvalidArgumentException(\sprintf('Format "%s" invalid (%s).', $format, implode(', ', [self::COOKIES_FLAT, self::COOKIES_ARRAY])));
        }

        if (self::COOKIES_ARRAY === $format) {
            return $this->cookies;
        }

        $flattenedCookies = [];
        foreach ($this->cookies as $path) {
            foreach ($path as $cookies) {
                foreach ($cookies as $cookie) {
                    $flattenedCookies[] = $cookie;
                }
            }
        }

        return $flattenedCookies;
    }

    /**
     * Clears a cookie in the browser.
     */
    public function clearCookie(string $name, ?string $path = '/', ?string $domain = null, bool $secure = false, bool $httpOnly = true, ?string $sameSite = null, bool $partitioned = false): void
    {
        $this->setCookie(new Cookie($name, null, 1, $path, $domain, $secure, $httpOnly, false, $sameSite, $partitioned));
    }

    /**
     * @see HeaderUtils::makeDisposition()
     */
    public function makeDisposition(string $disposition, string $filename, string $filenameFallback = ''): string
    {
        return HeaderUtils::makeDisposition($disposition, $filename, $filenameFallback);
    }

    /**
     * Returns the calculated value of the cache-control header.
     *
     * This considers several other headers and calculates or modifies the
     * cache-control header to a sensible, conservative value.
     */
    protected function computeCacheControlValue(): string
    {
        if (!$this->cacheControl) {
            if (\array_key_exists('last-modified', $this->headers) || \array_key_exists('expires', $this->headers)) {
                return 'private, must-revalidate'; // allows for heuristic expiration (RFC 7234 Section 4.2.2) in the case of "Last-Modified"
            }

            // conservative by default
            return 'no-cache, private';
        }

        $header = $this->getCacheControlHeader();
        if (isset($this->cacheControl['public']) || isset($this->cacheControl['private'])) {
            return $header;
        }

        // public if s-maxage is defined, private otherwise
        if (!isset($this->cacheControl['s-maxage'])) {
            return $header.', private';
        }

        return $header;
    }

    protected function getCacheControlHeader(): string
    {
        if ($this->cacheControl === $this->tokenCacheControl[0]) {
            return $this->tokenCacheControl[1];
        }

        ksort($this->cacheControl);
        $header = '';

        foreach ($this->cacheControl as $name => $value) {
            // Lowercase names and values made of token chars are written as is and parse back to themselves
            if ('' === $name || \strlen($name) !== strspn($name, self::LOWERCASE_TOKEN_CHARS) || true !== $value && (!\is_string($value) || '' === $value || \strlen($value) !== strspn($value, self::TOKEN_CHARS))) {
                return parent::getCacheControlHeader();
            }

            $header .= ', '.(true === $value ? $name : $name.'='.$value);
        }

        $this->tokenCacheControl = [$this->cacheControl, $header = substr($header, 2)];

        return $header;
    }

    protected function parseCacheControl(string $header): array
    {
        [$directives, $tokenHeader] = $this->tokenCacheControl;

        if ($header === $tokenHeader) {
            return $directives;
        }

        if ($header === $tokenHeader.', private') {
            $directives['private'] = true;

            return $directives;
        }

        return self::DEFAULT_CACHE_CONTROL[$header] ?? parent::parseCacheControl($header);
    }

    private function initDefaults(): void
    {
        if (!isset($this->headers['cache-control'])) {
            // Subclasses may override set() or computeCacheControlValue().
            // Without any cache related header, the computed value is the
            // conservative default and $this->cacheControl stays empty.
            if (self::class === static::class
                && !isset($this->headers['etag'])
                && !isset($this->headers['last-modified'])
                && !isset($this->headers['expires'])) {
                $this->headers['cache-control'] = ['no-cache, private'];
                $this->computedCacheControl = self::DEFAULT_CACHE_CONTROL['no-cache, private'];
                $this->headerNames['cache-control'] = 'Cache-Control';
            } else {
                $this->set('Cache-Control', '');
            }
        }

        /* RFC2616 - 14.18 says all Responses need to have a Date */
        if (!isset($this->headers['date'])) {
            $this->initDate();
        }
    }

    private function initDate(): void
    {
        // The Date header has a one second granularity, so its value can be
        // shared by every response created within the same second.
        if (self::class === static::class) {
            $time = time();
            if ($time !== self::$dateHeader[0]) {
                self::$dateHeader = [$time, gmdate('D, d M Y H:i:s', $time).' GMT'];
            }

            $this->headers['date'] = [self::$dateHeader[1]];
            $this->headerNames['date'] = 'Date';

            return;
        }

        $this->set('Date', gmdate('D, d M Y H:i:s').' GMT');
    }
}
