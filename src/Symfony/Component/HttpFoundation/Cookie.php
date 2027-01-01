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
 * Represents a cookie.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class Cookie
{
    public const SAMESITE_NONE = 'none';
    public const SAMESITE_LAX = 'lax';
    public const SAMESITE_STRICT = 'strict';

    protected int $expire;
    protected string $path;

    private ?string $sameSite = null;
    private bool $secureDefault = false;
    /** @var array<string, string> The invalid parts that fromString() received, which are sent back as they are */
    private array $toleratedParts = [];

    private const RESERVED_CHARS_LIST = "=,; \t\r\n\v\f";
    private const RESERVED_CHARS_FROM = ['=', ',', ';', ' ', "\t", "\r", "\n", "\v", "\f"];
    private const RESERVED_CHARS_TO = ['%3D', '%2C', '%3B', '%20', '%09', '%0D', '%0A', '%0B', '%0C'];

    // same list as above minus "=", which PHP allows in the path and domain attributes
    private const RESERVED_ATTR_CHARS_LIST = ",; \t\r\n\v\f";

    /**
     * Creates cookie from raw header string.
     *
     * The parts of the header that contain invalid characters are kept as they are, so that cookies set by another server can be forwarded.
     */
    public static function fromString(string $cookie, bool $decode = false): static
    {
        $data = [
            'expires' => 0,
            'path' => '/',
            'domain' => null,
            'secure' => null,
            'httponly' => false,
            'raw' => !$decode,
            'samesite' => null,
            'partitioned' => false,
        ];

        [$pair, $attributes] = explode(';', $cookie, 2) + ['', ''];
        $part = explode('=', $pair, 2);

        $name = trim($part[0]);
        $value = isset($part[1]) ? trim($part[1]) : null;
        $name = $decode ? urldecode($name) : $name;
        $value = $decode && null !== $value ? urldecode($value) : $value;

        foreach (explode(';', $attributes) as $attribute) {
            $attribute = explode('=', $attribute, 2);
            $attributeName = strtolower(trim($attribute[0]));
            $attributeValue = trim($attribute[1] ?? '');

            if ('raw' === $attributeName || !\array_key_exists($attributeName, $data) && 'max-age' !== $attributeName) {
                continue;
            }

            if (\in_array($attributeName, ['secure', 'httponly', 'partitioned'], true)) {
                $attributeValue = true;
            } elseif ('expires' === $attributeName) {
                // double quotes are delimiters in cookie dates, see RFC 6265, section 5.1.1
                $attributeValue = str_replace('"', '', $attributeValue);

                if (is_numeric($attributeValue)) {
                    $attributeValue = self::expiresTimestamp($attributeValue);
                } elseif (false === $attributeValue = strtotime($attributeValue)) {
                    continue;
                } else {
                    $attributeValue = max(1, $attributeValue);
                }
            } elseif ('max-age' === $attributeName) {
                if (!preg_match('/^-?\d+$/D', $attributeValue)) {
                    continue;
                }
            } elseif ('samesite' === $attributeName) {
                $attributeValue = strtolower($attributeValue);

                if (!\in_array($attributeValue, [self::SAMESITE_LAX, self::SAMESITE_STRICT, self::SAMESITE_NONE], true)) {
                    continue;
                }
            }

            $data[$attributeName] = $attributeValue;
        }

        if (isset($data['max-age'])) {
            $maxAge = (int) $data['max-age'];
            $now = time();

            if ($maxAge > 0) {
                $data['expires'] = $now + min($maxAge, \PHP_INT_MAX - $now);
            } elseif ($data['expires'] > $now) {
                $data['expires'] = $now;
            } elseif (0 === $data['expires']) {
                $data['expires'] = 1;
            }
        }

        $cookie = new static($name, $value, $data['expires'], $data['path'], $data['domain'], $data['secure'], $data['httponly'], $data['raw'], $data['samesite'], $data['partitioned']);
        $cookie->toleratedParts = $cookie->getInvalidParts();

        return $cookie;
    }

    /**
     * @see self::__construct
     *
     * @param self::SAMESITE_*|''|null $sameSite
     *
     * @stable-parameter-names
     */
    public static function create(string $name, ?string $value = null, int|string|\DateTimeInterface $expire = 0, ?string $path = '/', ?string $domain = null, ?bool $secure = null, bool $httpOnly = true, bool $raw = false, ?string $sameSite = self::SAMESITE_LAX, bool $partitioned = false): self
    {
        return new self($name, $value, $expire, $path, $domain, $secure, $httpOnly, $raw, $sameSite, $partitioned);
    }

    /**
     * @param string                        $name     The name of the cookie
     * @param string|null                   $value    The value of the cookie
     * @param int|string|\DateTimeInterface $expire   The time the cookie expires
     * @param string|null                   $path     The path on the server in which the cookie will be available on
     * @param string|null                   $domain   The domain that the cookie is available to
     * @param bool|null                     $secure   Whether the client should send back the cookie only over HTTPS or null to auto-enable this when the request is already using HTTPS
     * @param bool                          $httpOnly Whether the cookie will be made accessible only through the HTTP protocol
     * @param bool                          $raw      Whether the cookie value should be sent with no url encoding
     * @param self::SAMESITE_*|''|null      $sameSite Whether the cookie will be available for cross-site requests
     *
     * @throws \InvalidArgumentException
     *
     * @stable-parameter-names
     */
    public function __construct(
        protected string $name,
        protected ?string $value = null,
        int|string|\DateTimeInterface $expire = 0,
        ?string $path = '/',
        protected ?string $domain = null,
        protected ?bool $secure = null,
        protected bool $httpOnly = true,
        private bool $raw = false,
        ?string $sameSite = self::SAMESITE_LAX,
        private bool $partitioned = false,
    ) {
        // from PHP source code
        if ($raw && false !== strpbrk($name, self::RESERVED_CHARS_LIST)) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" contains invalid characters.', $name));
        }

        if ('' === $name) {
            throw new \InvalidArgumentException('The cookie name cannot be empty.');
        }

        self::validateAttribute('path', $path);
        self::validateAttribute('domain', $domain);
        self::validateNamePrefix($name, $secure, $domain, $path ?: '/', $httpOnly);

        $this->expire = self::expiresTimestamp($expire);
        $this->path = $path ?: '/';
        $this->sameSite = $this->withSameSite($sameSite)->sameSite;
    }

    /**
     * Creates a cookie copy with a new value.
     */
    public function withValue(?string $value): static
    {
        $cookie = clone $this;
        $cookie->value = $value;

        return $cookie;
    }

    /**
     * Creates a cookie copy with a new domain that the cookie is available to.
     */
    public function withDomain(?string $domain): static
    {
        self::validateAttribute('domain', $domain);
        self::validateNamePrefix($this->name, $this->secure, $domain, $this->path, $this->httpOnly);

        $cookie = clone $this;
        $cookie->domain = $domain;

        return $cookie;
    }

    /**
     * Creates a cookie copy with a new time the cookie expires.
     */
    public function withExpires(int|string|\DateTimeInterface $expire = 0): static
    {
        $cookie = clone $this;
        $cookie->expire = self::expiresTimestamp($expire);

        return $cookie;
    }

    /**
     * Converts expires formats to a unix timestamp.
     */
    private static function expiresTimestamp(int|string|\DateTimeInterface $expire = 0): int
    {
        // convert expiration time to a Unix timestamp
        if ($expire instanceof \DateTimeInterface) {
            $expire = \PHP_INT_SIZE >= 8 ? $expire->getTimestamp() : $expire->format('U');
        } elseif (!is_numeric($expire)) {
            $parsed = date_parse($expire);

            if (!$parsed['error_count'] && !isset($parsed['zone_type']) && false === $parsed['year'] && false === $parsed['month'] && false === $parsed['day']) {
                // unlike strtotime(), modify() keeps the DST offset of the current time during the repeated hour of a DST change
                $expire = (new \DateTimeImmutable('@'.time()))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify($expire)->getTimestamp();
            } elseif (false === $expire = strtotime($expire)) {
                throw new \InvalidArgumentException('The cookie expiration time is not valid.');
            }
        }

        return 0 < $expire ? (int) $expire : 0;
    }

    /**
     * Rejects the characters that PHP's setcookie() also rejects in the path and domain attributes.
     */
    private static function validateAttribute(string $attribute, ?string $value): void
    {
        if (null !== $value && false !== strpbrk($value, self::RESERVED_ATTR_CHARS_LIST)) {
            throw new \InvalidArgumentException(\sprintf('The cookie %s "%s" contains invalid characters.', $attribute, $value));
        }
    }

    /**
     * Creates a cookie copy with a new path on the server in which the cookie will be available on.
     */
    public function withPath(string $path): static
    {
        self::validateAttribute('path', $path);
        self::validateNamePrefix($this->name, $this->secure, $this->domain, '' === $path ? '/' : $path, $this->httpOnly);

        $cookie = clone $this;
        $cookie->path = '' === $path ? '/' : $path;

        return $cookie;
    }

    /**
     * Creates a cookie copy that only be transmitted over a secure HTTPS connection from the client.
     */
    public function withSecure(bool $secure = true): static
    {
        self::validateNamePrefix($this->name, $secure, $this->domain, $this->path, $this->httpOnly);

        $cookie = clone $this;
        $cookie->secure = $secure;

        return $cookie;
    }

    /**
     * Creates a cookie copy that be accessible only through the HTTP protocol.
     */
    public function withHttpOnly(bool $httpOnly = true): static
    {
        self::validateNamePrefix($this->name, $this->secure, $this->domain, $this->path, $httpOnly);

        $cookie = clone $this;
        $cookie->httpOnly = $httpOnly;

        return $cookie;
    }

    /**
     * Creates a cookie copy that uses no url encoding.
     */
    public function withRaw(bool $raw = true): static
    {
        if ($raw && false !== strpbrk($this->name, self::RESERVED_CHARS_LIST)) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" contains invalid characters.', $this->name));
        }

        $cookie = clone $this;
        $cookie->raw = $raw;

        return $cookie;
    }

    /**
     * Creates a cookie copy with SameSite attribute.
     *
     * @param self::SAMESITE_*|''|null $sameSite
     */
    public function withSameSite(?string $sameSite): static
    {
        if ('' === $sameSite) {
            $sameSite = null;
        } elseif (null !== $sameSite) {
            $sameSite = strtolower($sameSite);
        }

        if (!\in_array($sameSite, [self::SAMESITE_LAX, self::SAMESITE_STRICT, self::SAMESITE_NONE, null], true)) {
            throw new \InvalidArgumentException('The "sameSite" parameter value is not valid.');
        }

        $cookie = clone $this;
        $cookie->sameSite = $sameSite;

        return $cookie;
    }

    /**
     * Creates a cookie copy that is tied to the top-level site in cross-site context.
     */
    public function withPartitioned(bool $partitioned = true): static
    {
        $cookie = clone $this;
        $cookie->partitioned = $partitioned;

        return $cookie;
    }

    /**
     * Returns the cookie as a string.
     */
    public function __toString(): string
    {
        if ($invalidParts = array_diff_assoc($this->getInvalidParts(), $this->toleratedParts)) {
            $part = array_key_first($invalidParts);

            throw new \InvalidArgumentException('value' === $part ? \sprintf('The raw value of the cookie "%s" contains invalid characters.', $this->getName()) : \sprintf('The cookie %s "%s" contains invalid characters.', $part, $invalidParts[$part]));
        }

        if ($this->isRaw()) {
            $str = $this->getName();
        } else {
            $str = str_replace(self::RESERVED_CHARS_FROM, self::RESERVED_CHARS_TO, $this->getName());
        }

        $str .= '=';

        if ('' === (string) $this->getValue()) {
            $str .= 'deleted; expires='.gmdate('D, d M Y H:i:s T', time() - 31536001).'; Max-Age=0';
        } else {
            $str .= $this->isRaw() ? $this->getValue() : rawurlencode($this->getValue());

            if (0 !== $this->getExpiresTime()) {
                $str .= '; expires='.gmdate('D, d M Y H:i:s T', $this->getExpiresTime()).'; Max-Age='.$this->getMaxAge();
            }
        }

        if ($this->getPath()) {
            $str .= '; path='.$this->getPath();
        }

        if ($this->getDomain()) {
            $str .= '; domain='.$this->getDomain();
        }

        if ($this->isSecure()) {
            $str .= '; secure';
        }

        if ($this->isHttpOnly()) {
            $str .= '; httponly';
        }

        if (null !== $this->getSameSite()) {
            $str .= '; samesite='.$this->getSameSite();
        }

        if ($this->isPartitioned()) {
            $str .= '; partitioned';
        }

        return $str;
    }

    /**
     * Gets the name of the cookie.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Gets the value of the cookie.
     */
    public function getValue(): ?string
    {
        return $this->value;
    }

    /**
     * Gets the domain that the cookie is available to.
     */
    public function getDomain(): ?string
    {
        return $this->domain;
    }

    /**
     * Gets the time the cookie expires.
     */
    public function getExpiresTime(): int
    {
        return $this->expire;
    }

    /**
     * Gets the max-age attribute.
     */
    public function getMaxAge(): int
    {
        $maxAge = $this->expire - time();

        return max(0, $maxAge);
    }

    /**
     * Gets the path on the server in which the cookie will be available on.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Checks whether the cookie should only be transmitted over a secure HTTPS connection from the client.
     */
    public function isSecure(): bool
    {
        return $this->secure ?? $this->secureDefault;
    }

    /**
     * Checks whether the cookie will be made accessible only through the HTTP protocol.
     */
    public function isHttpOnly(): bool
    {
        return $this->httpOnly;
    }

    /**
     * Whether this cookie is about to be cleared.
     */
    public function isCleared(): bool
    {
        return 0 !== $this->expire && $this->expire < time();
    }

    /**
     * Checks if the cookie value should be sent with no url encoding.
     */
    public function isRaw(): bool
    {
        return $this->raw;
    }

    /**
     * Checks whether the cookie should be tied to the top-level site in cross-site context.
     */
    public function isPartitioned(): bool
    {
        return $this->partitioned;
    }

    /**
     * @return self::SAMESITE_*|null
     */
    public function getSameSite(): ?string
    {
        return $this->sameSite;
    }

    /**
     * @param bool $default The default value of the "secure" flag when it is set to null
     */
    public function setSecureDefault(bool $default): void
    {
        $this->secureDefault = $default;
    }

    /**
     * Returns the parts of the serialized cookie that don't follow the grammar that servers must respect.
     *
     * @see https://www.rfc-editor.org/rfc/rfc10025.html#section-4.1.1
     *
     * @return array<string, string>
     */
    private function getInvalidParts(): array
    {
        $parts = [];

        if ($this->isRaw()) {
            if (preg_match('/[^!#$%&\'*+\-.^_`|~0-9A-Za-z]/', $this->getName())) {
                $parts['name'] = $this->getName();
            }

            if (!preg_match('/^("?)[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*+\1$/D', $value = (string) $this->getValue())) {
                $parts['value'] = $value;
            }
        }

        if (preg_match('/[^\x21-\x2B\x2D-\x3A\x3C-\x7E]/', $this->getPath())) {
            $parts['path'] = $this->getPath();
        }

        // the grammar doesn't allow underscores in domains, but browsers accept them
        if ('' !== ($domain = (string) $this->getDomain()) && !preg_match('/^\.?(?=.{1,253}$)([a-z\d_](?:[a-z\d_-]{0,61}[a-z\d_])?)(?:\.(?1))*+$/Di', $domain)) {
            $parts['domain'] = $domain;
        }

        return $parts;
    }

    /**
     * Rejects prefixed names combined with attributes that make browsers discard the cookie.
     *
     * @see https://www.rfc-editor.org/rfc/rfc10025.html#section-5.4
     * @see https://datatracker.ietf.org/doc/html/draft-ietf-httpbis-layered-cookies-02#section-4.1.3
     */
    private static function validateNamePrefix(string $name, ?bool $secure, ?string $domain, string $path, bool $httpOnly): void
    {
        // browsers ignore the case of the prefixes
        $prefix = strtolower($name);

        if (false === $secure && (str_starts_with($prefix, '__secure-') || str_starts_with($prefix, '__host-') || str_starts_with($prefix, '__http-'))) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" uses a reserved prefix, which requires the "secure" flag to be enabled.', $name));
        }

        if (!$httpOnly && (str_starts_with($prefix, '__http-') || str_starts_with($prefix, '__host-http-'))) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" uses a reserved prefix, which requires the "httpOnly" flag to be enabled.', $name));
        }

        if (!str_starts_with($prefix, '__host-')) {
            return;
        }

        if ('' !== (string) $domain) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" uses the "__Host-" prefix, which requires the cookie to have no "domain" attribute.', $name));
        }

        if ('/' !== $path) {
            throw new \InvalidArgumentException(\sprintf('The cookie name "%s" uses the "__Host-" prefix, which requires the cookie path to be "/".', $name));
        }
    }
}
