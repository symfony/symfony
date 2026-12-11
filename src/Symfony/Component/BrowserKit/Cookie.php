<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\BrowserKit;

use Symfony\Component\BrowserKit\Exception\InvalidArgumentException;
use Symfony\Component\BrowserKit\Exception\UnexpectedValueException;

/**
 * Cookie represents an HTTP cookie.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class Cookie
{
    /**
     * The longest lifetime of the cookies received from a server: 400 days, as in browsers.
     */
    private const MAX_LIFETIME = 34560000;

    protected string $value;
    protected ?string $expires = null;
    protected string $path;
    protected string $rawValue;
    private bool $hostOnly = false;

    /**
     * Sets a cookie.
     *
     * @param string          $name         The cookie name
     * @param string|null     $value        The value of the cookie
     * @param string|int|null $expires      The time the cookie expires
     * @param string|null     $path         The path on the server in which the cookie will be available on
     * @param string          $domain       The domain that the cookie is available
     * @param bool            $secure       Indicates that the cookie should only be transmitted over a secure HTTPS connection from the client
     * @param bool            $httponly     The cookie httponly flag
     * @param bool            $encodedValue Whether the value is encoded or not
     * @param string|null     $samesite     The cookie samesite attribute
     */
    public function __construct(
        private string $name,
        ?string $value,
        string|int|null $expires = null,
        ?string $path = null,
        private string $domain = '',
        private bool $secure = false,
        private bool $httponly = true,
        bool $encodedValue = false,
        private ?string $samesite = null,
    ) {
        if ($encodedValue) {
            $this->rawValue = $value ?? '';
            $this->value = rawurldecode($this->rawValue);
        } else {
            $this->value = $value ?? '';
            $this->rawValue = rawurlencode($this->value);
        }
        $this->path = $path ?: '/';

        if (null !== $expires) {
            $timestampAsDateTime = \DateTimeImmutable::createFromFormat('U', $expires);
            if (false === $timestampAsDateTime) {
                throw new UnexpectedValueException(\sprintf('The cookie expiration time "%s" is not valid.', $expires));
            }

            $this->expires = $timestampAsDateTime->format('U');
        }
    }

    /**
     * Returns the HTTP representation of the Cookie.
     */
    public function __toString(): string
    {
        $cookie = \sprintf('%s=%s', $this->name, $this->rawValue);

        if (null !== $this->expires) {
            $dateTime = \PHP_INT_SIZE >= 8 ? \DateTimeImmutable::createFromTimestamp((int) $this->expires) : \DateTimeImmutable::createFromFormat('U', $this->expires, new \DateTimeZone('GMT'));
            $cookie .= '; expires='.str_replace('+0000', '', $dateTime->format('D, d M Y H:i:s T'));
        }

        if ('' !== $this->domain) {
            $cookie .= '; domain='.$this->domain;
        }

        if ($this->path) {
            $cookie .= '; path='.$this->path;
        }

        if ($this->secure) {
            $cookie .= '; secure';
        }

        if ($this->httponly) {
            $cookie .= '; httponly';
        }

        if (null !== $this->samesite) {
            $cookie .= '; samesite='.$this->samesite;
        }

        return $cookie;
    }

    /**
     * Creates a Cookie instance from a Set-Cookie header value.
     *
     * @throws InvalidArgumentException
     */
    public static function fromString(string $cookie, ?string $url = null): static
    {
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $cookie)) {
            throw new InvalidArgumentException('The cookie string contains invalid control characters.');
        }

        $parts = explode(';', $cookie);
        $pair = array_shift($parts);
        [$name, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : ['', $pair];
        $name = trim($name, " \t");
        $value = trim($value, " \t");

        if ('' === $name && '' === $value) {
            throw new InvalidArgumentException('The cookie name and value cannot both be empty.');
        }

        if (\strlen($name) + \strlen($value) > 4096) {
            throw new InvalidArgumentException('The cookie name and value exceed 4096 bytes.');
        }

        $values = [
            'name' => $name,
            'value' => $value,
            'expires' => null,
            'path' => '/',
            'domain' => '',
            'secure' => false,
            'httponly' => false,
            'passedRawValue' => true,
            'samesite' => null,
        ];

        if (null !== $url) {
            if (false === ($urlParts = parse_url($url)) || !isset($urlParts['host'])) {
                throw new InvalidArgumentException(\sprintf('The URL "%s" is not valid.', $url));
            }

            $values['domain'] = strtolower($urlParts['host']);
            $values['path'] = isset($urlParts['path']) ? substr($urlParts['path'], 0, strrpos($urlParts['path'], '/')) : '';
        }

        $defaultDomain = $values['domain'];
        $defaultPath = $values['path'];
        $maxAge = null;
        $hostOnly = null !== $url;

        foreach ($parts as $part) {
            [$attribute, $attributeValue] = explode('=', $part, 2) + [1 => ''];
            $attribute = strtolower(trim($attribute));
            $attributeValue = trim($attributeValue, " \t");

            if (\strlen($attributeValue) > 1024) {
                continue;
            }

            if ('secure' === $attribute) {
                // Ignore the secure flag if the original URI is not given or is not HTTPS
                if (null === $url || !isset($urlParts['scheme']) || 'https' !== strtolower($urlParts['scheme'])) {
                    continue;
                }

                $values['secure'] = true;
            } elseif ('httponly' === $attribute) {
                $values['httponly'] = true;
            } elseif ('expires' === $attribute) {
                $values['expires'] = self::parseDate($attributeValue) ?? $values['expires'];
            } elseif ('max-age' === $attribute) {
                if (preg_match('/^-?\d+$/D', $attributeValue)) {
                    $maxAge = (int) $attributeValue;
                }
            } elseif ('path' === $attribute) {
                $values['path'] = str_starts_with($attributeValue, '/') ? $attributeValue : $defaultPath;
            } elseif ('domain' === $attribute) {
                $attributeValue = strtolower(str_starts_with($attributeValue, '.') ? substr($attributeValue, 1) : $attributeValue);
                $hostOnly = null !== $url && '' === $attributeValue;
                $values['domain'] = '' === $attributeValue ? $defaultDomain : $attributeValue;
            } elseif ('samesite' === $attribute) {
                $values['samesite'] = $attributeValue;
            }
        }

        // a host can set a cookie for a public suffix that is its own name, but only for itself (RFC 6265 section 5.3)
        if (!$hostOnly && null !== $url && !str_contains($domain = strtolower(trim($values['domain'], '.')), '.') && strtolower(rtrim($urlParts['host'], '.')) === $domain) {
            $hostOnly = true;
            $values['domain'] = strtolower($urlParts['host']);
        }

        // 1 is the earliest expiration time, 0 means a session cookie
        if (null !== $maxAge) {
            $values['expires'] = 0 < $maxAge ? time() + min($maxAge, self::MAX_LIFETIME) : 1;
        } elseif (null !== $values['expires']) {
            $values['expires'] = max(1, min($values['expires'], time() + self::MAX_LIFETIME));
        }

        $cookie = new static(
            $values['name'],
            $values['value'],
            $values['expires'],
            $values['path'],
            $values['domain'],
            $values['secure'],
            $values['httponly'],
            $values['passedRawValue'],
            $values['samesite']
        );
        $cookie->hostOnly = $hostOnly;

        return $cookie;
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
    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * Gets the raw value of the cookie.
     */
    public function getRawValue(): string
    {
        return $this->rawValue;
    }

    /**
     * Gets the expires time of the cookie.
     */
    public function getExpiresTime(): ?string
    {
        return $this->expires;
    }

    /**
     * Gets the path of the cookie.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Gets the domain of the cookie.
     */
    public function getDomain(): string
    {
        return $this->domain;
    }

    /**
     * Returns true if the cookie is sent only to the host that set it, not to its subdomains.
     */
    public function isHostOnly(): bool
    {
        return $this->hostOnly;
    }

    /**
     * Returns the secure flag of the cookie.
     */
    public function isSecure(): bool
    {
        return $this->secure;
    }

    /**
     * Returns the httponly flag of the cookie.
     */
    public function isHttpOnly(): bool
    {
        return $this->httponly;
    }

    /**
     * Returns true if the cookie has expired.
     */
    public function isExpired(): bool
    {
        return null !== $this->expires && 0 != $this->expires && $this->expires <= time();
    }

    /**
     * Gets the samesite attribute of the cookie.
     */
    public function getSameSite(): ?string
    {
        return $this->samesite;
    }

    /**
     * Parses a date like browsers do: the parts can be in any order, and the day of the week and the time zone are ignored.
     *
     * @see https://www.rfc-editor.org/rfc/rfc10025.html#section-5.1.1
     */
    private static function parseDate(string $date): ?string
    {
        $time = $day = $month = $year = null;

        foreach (preg_split('/[\x09\x20-\x2F\x3B-\x40\x5B-\x60\x7B-\x7E]+/', $date) as $token) {
            if (null === $time && preg_match('/^(\d{1,2}):(\d{1,2}):(\d{1,2})(?!\d)/', $token, $matches)) {
                $time = $matches;
            } elseif (null === $day && preg_match('/^\d{1,2}(?!\d)/', $token, $matches)) {
                $day = (int) $matches[0];
            } elseif (null === $month && preg_match('/^(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/i', $token, $matches)) {
                $month = date_parse($matches[0])['month'];
            } elseif (null === $year && preg_match('/^\d{2,4}(?!\d)/', $token, $matches)) {
                $year = (int) $matches[0];
            }
        }

        if (null === $time || null === $day || null === $month || null === $year) {
            return null;
        }

        if ($year < 100) {
            $year += $year < 70 ? 2000 : 1900;
        }

        if ($year < 1601 || !checkdate($month, $day, $year) || $time[1] > 23 || $time[2] > 59 || $time[3] > 59) {
            return null;
        }

        return (new \DateTimeImmutable('@0'))->setDate($year, $month, $day)->setTime((int) $time[1], (int) $time[2], (int) $time[3])->format('U');
    }
}
