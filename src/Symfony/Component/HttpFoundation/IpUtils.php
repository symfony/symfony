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
 * Http utility functions.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class IpUtils
{
    /**
     * Ranges that a server must not connect to: the private networks, plus the documentation, benchmarking
     * and other special-purpose ranges listed below. This is a deny list for outgoing requests, so it also
     * covers the IPv6 prefixes that embed an IPv4 address (IPv4-mapped, IPv4-compatible, 6to4, Teredo,
     * NAT64). A remote client can present such an address as its own, so this list must not serve as an
     * allow list of trusted proxies: use PRIVATE_RANGES for that.
     */
    public const PRIVATE_SUBNETS = [
        '127.0.0.0/8',     // RFC1700 (Loopback)
        '10.0.0.0/8',      // RFC1918
        '192.168.0.0/16',  // RFC1918
        '192.0.0.0/24',    // IETF Protocol Assignments (RFC 6890)
        '192.0.2.0/24',    // Documentation Ranges TEST-NET-1 (RFC 5737)
        '198.51.100.0/24', // Documentation Ranges TEST-NET-2 (RFC 5737)
        '203.0.113.0/24',  // Documentation Ranges TEST-NET-3 (RFC 5737)
        '172.16.0.0/12',   // RFC1918
        '169.254.0.0/16',  // RFC3927
        '192.88.99.0/24',  // 6to4 Relay Anycast (RFC 7526, deprecated)
        '198.18.0.0/15',   // IPv4 Benchmarking (RFC 2544)
        '0.0.0.0/8',       // RFC5735
        '240.0.0.0/4',     // RFC1112
        '100.64.0.0/10',   // RFC6598
        '224.0.0.0/4',     // RFC5771 (IPv4 multicast)
        '::1/128',         // Loopback
        'fc00::/7',        // Unique Local Address
        'fe80::/10',       // Link Local Address
        'fec0::/10',       // Site-Local Addresses, deprecated by RFC 3879
        '::ffff:0:0/96',   // IPv4-mapped IPv6 addresses (RFC 4291 section 2.5.5.2)
        '::/128',          // Unspecified address
        '::/96',           // IPv4-compatible IPv6 addresses (RFC 4291 section 2.5.5.1)
        '100::/64',        // Discard prefix (RFC 6666)
        '2002::/16',       // 6to4 (RFC 3056)
        '2001::/32',       // Teredo tunneling (RFC 4380)
        '2001:db8::/32',   // Documentation Ranges (RFC 3849)
        '2001:0002::/48',  // IPv6 Benchmarking (RFC 5180 and corrections)
        '64:ff9b::/96',    // NAT64 well-known prefix (RFC 6052)
        '64:ff9b:1::/48',  // NAT64 local-use prefix (RFC 8215)
        'ff00::/8',        // RFC4291 (IPv6 multicast)
    ];

    /**
     * Ranges reserved for private networks, which a reverse proxy in front of the application can live in.
     *
     * Unlike PRIVATE_SUBNETS, this list holds no prefix that a remote client can present as its own address,
     * so it can serve as an allow list, as Request::setTrustedProxies() does for "private_ranges".
     * An IPv4-mapped IPv6 address is matched as the IPv4 host it embeds.
     */
    public const PRIVATE_RANGES = [
        '127.0.0.0/8',    // RFC1700 (Loopback)
        '10.0.0.0/8',     // RFC1918
        '172.16.0.0/12',  // RFC1918
        '192.168.0.0/16', // RFC1918
        '169.254.0.0/16', // RFC3927
        '100.64.0.0/10',  // RFC6598
        '::1/128',        // Loopback
        'fc00::/7',       // Unique Local Address
        'fe80::/10',      // Link Local Address
    ];

    private static array $checkedIps = [];

    /**
     * This class should not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Checks if an IPv4 or IPv6 address is contained in the list of given IPs or subnets.
     *
     * @param string|array $ips List of IPs or subnets (can be a string if only a single one)
     */
    public static function checkIp(string $requestIp, string|array $ips): bool
    {
        if (!\is_array($ips)) {
            $ips = [$ips];
        }

        $method = substr_count($requestIp, ':') > 1 ? 'checkIp6' : 'checkIp4';
        $embeddedIp4 = null;

        // An IPv4-mapped IPv6 address is the address of an IPv4 host, so it is also checked against IPv4 subnets as that host
        if ('checkIp6' === $method && filter_var($requestIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) && false !== ($packed = @inet_pton($requestIp)) && 16 === \strlen($packed) && "\0\0\0\0\0\0\0\0\0\0\xFF\xFF" === substr($packed, 0, 12)) {
            $embeddedIp4 = inet_ntop(substr($packed, 12));
        }

        foreach ($ips as $ip) {
            if (self::$method($requestIp, $ip)) {
                return true;
            }

            if (null !== $embeddedIp4 && !str_contains($ip, ':') && self::checkIp4($embeddedIp4, $ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compares two IPv4 addresses.
     * In case a subnet is given, it checks if it contains the request IP.
     *
     * @param string $ip IPv4 address or subnet in CIDR notation
     *
     * @return bool Whether the request IP matches the IP, or whether the request IP is within the CIDR subnet
     */
    public static function checkIp4(string $requestIp, string $ip): bool
    {
        $cacheKey = $requestIp.'-'.$ip.'-v4';
        if (null !== $cacheValue = self::getCacheResult($cacheKey)) {
            return $cacheValue;
        }

        if (!filter_var($requestIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            return self::setCacheResult($cacheKey, false);
        }

        if (str_contains($ip, '/')) {
            [$address, $netmask] = explode('/', $ip, 2);

            if ('0' === $netmask) {
                return self::setCacheResult($cacheKey, false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4));
            }

            // the cast would turn a number of several hundred digits into 0
            if (!ctype_digit($netmask) || 32 < $netmask) {
                return self::setCacheResult($cacheKey, false);
            }

            $netmask = (int) $netmask;
        } else {
            $address = $ip;
            $netmask = 32;
        }

        if (false === ip2long($address)) {
            return self::setCacheResult($cacheKey, false);
        }

        return self::setCacheResult($cacheKey, 0 === substr_compare(\sprintf('%032b', ip2long($requestIp)), \sprintf('%032b', ip2long($address)), 0, $netmask));
    }

    /**
     * Compares two IPv6 addresses.
     * In case a subnet is given, it checks if it contains the request IP.
     *
     * @author David Soria Parra <dsp at php dot net>
     *
     * @see https://github.com/dsp/v6tools
     *
     * @param string $ip IPv6 address or subnet in CIDR notation
     *
     * @throws \RuntimeException When IPV6 support is not enabled
     */
    public static function checkIp6(string $requestIp, string $ip): bool
    {
        $cacheKey = $requestIp.'-'.$ip.'-v6';
        if (null !== $cacheValue = self::getCacheResult($cacheKey)) {
            return $cacheValue;
        }

        if (!((\extension_loaded('sockets') && \defined('AF_INET6')) || @inet_pton('::1'))) {
            throw new \RuntimeException('Unable to check Ipv6. Check that PHP was not compiled with option "disable-ipv6".');
        }

        // Check to see if we were given a IP4 $requestIp or $ip by mistake
        if (!filter_var($requestIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return self::setCacheResult($cacheKey, false);
        }

        if (str_contains($ip, '/')) {
            [$address, $netmask] = explode('/', $ip, 2);

            if (!filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                return self::setCacheResult($cacheKey, false);
            }

            if ('' !== $netmask && '' === ltrim($netmask, '0')) {
                return self::setCacheResult($cacheKey, (bool) unpack('n*', @inet_pton($address)));
            }

            if (!ctype_digit($netmask) || 1 > (int) $netmask || 128 < (int) $netmask) {
                return self::setCacheResult($cacheKey, false);
            }

            $netmask = (int) $netmask;
        } else {
            if (!filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                return self::setCacheResult($cacheKey, false);
            }

            $address = $ip;
            $netmask = 128;
        }

        $bytesAddr = unpack('n*', @inet_pton($address));
        $bytesTest = unpack('n*', @inet_pton($requestIp));

        if (!$bytesAddr || !$bytesTest) {
            return self::setCacheResult($cacheKey, false);
        }

        for ($i = 1, $ceil = ceil($netmask / 16); $i <= $ceil; ++$i) {
            $left = $netmask - 16 * ($i - 1);
            $left = ($left <= 16) ? $left : 16;
            $mask = ~(0xFFFF >> $left) & 0xFFFF;
            if (($bytesAddr[$i] & $mask) != ($bytesTest[$i] & $mask)) {
                return self::setCacheResult($cacheKey, false);
            }
        }

        return self::setCacheResult($cacheKey, true);
    }

    /**
     * Anonymizes an IP/IPv6.
     *
     * Removes the last bytes of IPv4 and IPv6 addresses (1 byte for IPv4 and 8 bytes for IPv6 by default).
     *
     * @param int<0, 4>  $v4Bytes
     * @param int<0, 16> $v6Bytes
     *
     * @throws \InvalidArgumentException When $ip is not a valid IP address
     */
    public static function anonymize(string $ip, int $v4Bytes = 1, int $v6Bytes = 8): string
    {
        if ($v4Bytes < 0 || $v6Bytes < 0) {
            throw new \InvalidArgumentException('Cannot anonymize less than 0 bytes.');
        }

        if ($v4Bytes > 4 || $v6Bytes > 16) {
            throw new \InvalidArgumentException('Cannot anonymize more than 4 bytes for IPv4 and 16 bytes for IPv6.');
        }

        $wrappedIPv6 = false;
        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $wrappedIPv6 = true;
            $ip = substr($ip, 1, -1);
        }

        /*
         * If the IP contains a % symbol, then it is a local-link address with scoping according to RFC 4007
         * In that case, we only care about the part before the % symbol, as the following functions, can only work with
         * the IP address itself. As the scope can leak information (containing interface name), we do not want to
         * include it in our anonymized IP data.
         */
        if (str_contains($ip, '%')) {
            $ip = substr($ip, 0, strpos($ip, '%'));
        }

        $mappedIpV4MaskGenerator = static function (string $mask, int $bytesToAnonymize) {
            $mask .= str_repeat('ff', 4 - $bytesToAnonymize);
            $mask .= str_repeat('00', $bytesToAnonymize);

            return '::'.implode(':', str_split($mask, 4));
        };

        if (false === $packedAddress = inet_pton($ip)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid IP address.', $ip));
        }

        if (4 === \strlen($packedAddress)) {
            $mask = rtrim(str_repeat('255.', 4 - $v4Bytes).str_repeat('0.', $v4Bytes), '.');
        } elseif (str_starts_with($packedAddress, str_repeat("\0", 10)."\xff\xff")) {
            $mask = $mappedIpV4MaskGenerator('ffff', $v4Bytes);
        } elseif (str_starts_with($packedAddress, str_repeat("\0", 12))) {
            $mask = $mappedIpV4MaskGenerator('', $v4Bytes);
        } else {
            $mask = str_repeat('ff', 16 - $v6Bytes).str_repeat('00', $v6Bytes);
            $mask = implode(':', str_split($mask, 4));
        }
        $ip = inet_ntop($packedAddress & inet_pton($mask));

        if ($wrappedIPv6) {
            $ip = '['.$ip.']';
        }

        return $ip;
    }

    /**
     * Checks if an IPv4 or IPv6 address is contained in the list of private IP subnets.
     *
     * An IPv4-mapped, 6to4, Teredo or NAT64 address is checked as the IPv4 address it embeds:
     * connecting to it reaches that IPv4 address, and a client can present it only when that IPv4 address is its own.
     *
     * @throws \ValueError When $requestIp is not a valid IP address
     */
    public static function isPrivateIp(string $requestIp): bool
    {
        if (!filter_var($requestIp, \FILTER_VALIDATE_IP)) {
            throw new \ValueError(\sprintf('"%s" is not a valid IP address.', $requestIp));
        }

        return self::checkIp(self::getEmbeddedIp4($requestIp) ?? $requestIp, self::PRIVATE_SUBNETS);
    }

    private static function getEmbeddedIp4(string $ip): ?string
    {
        if (!str_contains($ip, ':') || false === $packed = @inet_pton($ip)) {
            return null;
        }

        return match (true) {
            // IPv4-mapped (::ffff:0:0/96): the last 32 bits
            "\0\0\0\0\0\0\0\0\0\0\xFF\xFF" === substr($packed, 0, 12) => inet_ntop(substr($packed, 12)),
            // NAT64 with the well-known prefix (64:ff9b::/96): the last 32 bits
            "\0\x64\xFF\x9B\0\0\0\0\0\0\0\0" === substr($packed, 0, 12) => inet_ntop(substr($packed, 12)),
            // 6to4 (2002::/16): the 32 bits after the prefix
            "\x20\x02" === substr($packed, 0, 2) => inet_ntop(substr($packed, 2, 4)),
            // Teredo (2001::/32): the public address of the client, inverted in the last 32 bits
            "\x20\x01\0\0" === substr($packed, 0, 4) => inet_ntop(~substr($packed, 12)),
            default => null,
        } ?: null;
    }

    private static function getCacheResult(string $cacheKey): ?bool
    {
        if (isset(self::$checkedIps[$cacheKey])) {
            // Move the item last in cache (LRU)
            $value = self::$checkedIps[$cacheKey];
            unset(self::$checkedIps[$cacheKey]);
            self::$checkedIps[$cacheKey] = $value;

            return self::$checkedIps[$cacheKey];
        }

        return null;
    }

    private static function setCacheResult(string $cacheKey, bool $result): bool
    {
        if (1000 < \count(self::$checkedIps)) {
            // stop memory leak if there are many keys
            self::$checkedIps = \array_slice(self::$checkedIps, 500, null, true);
        }

        return self::$checkedIps[$cacheKey] = $result;
    }
}
