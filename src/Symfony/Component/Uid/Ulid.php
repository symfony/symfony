<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Uid;

use Symfony\Component\Uid\Exception\InvalidArgumentException;

/**
 * A ULID is lexicographically sortable and contains a 48-bit timestamp and 80-bit of crypto-random entropy.
 *
 * @see https://github.com/ulid/spec
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class Ulid extends AbstractUid implements TimeOrderedUidInterface
{
    public const FORMAT_BINARY = 1;
    public const FORMAT_BASE_32 = 1 << 1;
    public const FORMAT_BASE_58 = 1 << 2;
    public const FORMAT_RFC_4122 = 1 << 3;
    public const FORMAT_RFC_9562 = self::FORMAT_RFC_4122;
    public const FORMAT_ALL = -1;

    protected const NIL = '00000000000000000000000000';
    protected const MAX = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

    private const RANDOM_MIN = '0000000000000000';
    private const RANDOM_MAX = 'ZZZZZZZZZZZZZZZZ';

    private static string $time = '';
    private static array $rand = [];

    public function __construct(?string $ulid = null)
    {
        if (null === $ulid) {
            $this->uid = static::generate();
        } elseif (self::NIL === $ulid) {
            $this->uid = self::NIL;
        } else {
            $this->uid = strtoupper($ulid);

            if (self::MAX === $this->uid) {
                $this->uid = self::MAX;
            } elseif (!self::isValidBase32($this->uid)) {
                throw new InvalidArgumentException('Invalid ULID.', $ulid);
            }
        }
    }

    /**
     * @param int-mask-of<Ulid::FORMAT_*> $format
     */
    public static function isValid(string $ulid/* , int $format = self::FORMAT_BASE_32 */): bool
    {
        $format = \func_num_args() > 1 ? (int) func_get_arg(1) : self::FORMAT_BASE_32;

        if (26 === \strlen($ulid) && !($format & self::FORMAT_BASE_32)) {
            return false;
        }

        if (false === $ulid = self::transformToBase32($ulid, $format)) {
            return false;
        }

        $upperUlid = strtoupper($ulid);

        if (self::NIL === $upperUlid && \in_array(static::class, [__CLASS__, NilUlid::class], true)) {
            return true;
        }

        if (self::MAX === $upperUlid && \in_array(static::class, [__CLASS__, MaxUlid::class], true)) {
            return true;
        }

        if (\in_array(static::class, [NilUlid::class, MaxUlid::class], true)) {
            return false;
        }

        return self::isValidBase32($upperUlid);
    }

    public static function fromString(string $ulid): static
    {
        if (36 === \strlen($ulid) && preg_match('{^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$}Di', $ulid)) {
            $ulid = hex2bin(str_replace('-', '', $ulid));
        } elseif (22 === \strlen($ulid) && 22 === strspn($ulid, BinaryUtil::BASE58[''])) {
            $ulid = str_pad(BinaryUtil::fromBase($ulid, BinaryUtil::BASE58), 16, "\0", \STR_PAD_LEFT);
        }

        if (16 !== \strlen($ulid)) {
            return match (strtr($ulid, 'z', 'Z')) {
                self::NIL => new NilUlid(),
                self::MAX => new MaxUlid(),
                default => new static($ulid),
            };
        }

        $ulid = self::binaryToBase32($ulid);

        if (self::NIL === $ulid) {
            return new NilUlid();
        }

        if (self::MAX === $ulid) {
            return new MaxUlid();
        }

        $u = new static(self::NIL);
        $u->uid = $ulid;

        return $u;
    }

    public function toBinary(): string
    {
        $ulid = strtr($this->uid, 'ABCDEFGHJKMNPQRSTVWXYZ', 'abcdefghijklmnopqrstuv');

        if (\PHP_INT_SIZE >= 8) {
            // 12 base-32 digits make 60 bits, which base_convert() handles exactly and which make 15 hex digits
            $ulid = \sprintf('%02s%015s%015s', base_convert(substr($ulid, 0, 2), 32, 16), base_convert(substr($ulid, 2, 12), 32, 16), base_convert(substr($ulid, 14), 32, 16));
        } else {
            $ulid = \sprintf('%02s%05s%05s%05s%05s%05s%05s',
                base_convert(substr($ulid, 0, 2), 32, 16),
                base_convert(substr($ulid, 2, 4), 32, 16),
                base_convert(substr($ulid, 6, 4), 32, 16),
                base_convert(substr($ulid, 10, 4), 32, 16),
                base_convert(substr($ulid, 14, 4), 32, 16),
                base_convert(substr($ulid, 18, 4), 32, 16),
                base_convert(substr($ulid, 22, 4), 32, 16)
            );
        }

        return hex2bin($ulid);
    }

    /**
     * Returns the identifier as a base32 case insensitive string.
     *
     * @see https://tools.ietf.org/html/rfc4648#section-6
     *
     * @example 09EJ0S614A9FXVG9C5537Q9ZE1 (len=26)
     */
    public function toBase32(): string
    {
        return $this->uid;
    }

    public function getDateTime(): \DateTimeImmutable
    {
        $time = strtr(substr($this->uid, 0, 10), 'ABCDEFGHJKMNPQRSTVWXYZ', 'abcdefghijklmnopqrstuv');

        if (\PHP_INT_SIZE >= 8) {
            $time = (int) base_convert($time, 32, 10);

            return \DateTimeImmutable::createFromTimestamp(intdiv($time, 1000))->setMicrosecond($time % 1000 * 1000);
        }

        $time = \sprintf('%02s%05s%05s',
            base_convert(substr($time, 0, 2), 32, 16),
            base_convert(substr($time, 2, 4), 32, 16),
            base_convert(substr($time, 6, 4), 32, 16)
        );
        $time = BinaryUtil::toBase(hex2bin($time), BinaryUtil::BASE10);

        if (4 > \strlen($time)) {
            $time = '000'.$time;
        }

        return \DateTimeImmutable::createFromFormat('U.u', substr_replace($time, '.', -3, 0));
    }

    /**
     * Returns the lowest and highest ULIDs sharing the timestamp, for range comparisons.
     *
     * Every ULID created during the given millisecond sorts between the two bounds:
     *
     *     [$min, $max] = Ulid::createBoundaries($time);
     *     // WHERE ulid BETWEEN :min AND :max
     *
     * @return array{static, static}
     */
    public static function createBoundaries(?\DateTimeInterface $time = null): array
    {
        if (null === $time) {
            $time = microtime(false);
            $time = substr($time, 11).substr($time, 2, 3);
        } elseif (0 > $time = $time->format('Uv')) {
            throw new InvalidArgumentException('The timestamp must be positive.');
        }

        $time = self::timestampToBase32($time);

        return [static::fromString($time.self::RANDOM_MIN), static::fromString($time.self::RANDOM_MAX)];
    }

    public static function generate(?\DateTimeInterface $time = null): string
    {
        if (null === $mtime = $time) {
            if (\PHP_INT_SIZE >= 8) {
                // microtime(true) is faster than microtime(false), and precise enough to give the exact microsecond
                $time = (string) intdiv((int) (microtime(true) * 1000000 + .5), 1000);
            } else {
                $time = microtime(false);
                $time = substr($time, 11).substr($time, 2, 3);
            }
        } elseif (0 > $time = $time->format('Uv')) {
            throw new InvalidArgumentException('The timestamp must be positive.');
        }

        if ($time > self::$time || (null !== $mtime && $time !== self::$time)) {
            randomize:
            if ($time > '281474976710655') {
                throw new InvalidArgumentException('The timestamp must fit in 48 bits.');
            }

            $r = unpack('n*', random_bytes(10));
            $r[1] |= ($r[5] <<= 4) & 0xF0000;
            $r[2] |= ($r[5] <<= 4) & 0xF0000;
            $r[3] |= ($r[5] <<= 4) & 0xF0000;
            $r[4] |= ($r[5] <<= 4) & 0xF0000;
            unset($r[5]);
            self::$rand = $r;
            self::$time = $time;
        } elseif ([1 => 0xFFFFF, 0xFFFFF, 0xFFFFF, 0xFFFFF] === self::$rand) {
            if (\PHP_INT_SIZE >= 8 || 10 > \strlen($time = self::$time)) {
                $time = (string) (1 + $time);
            } elseif ('999999999' === $mtime = substr($time, -9)) {
                $time = (1 + substr($time, 0, -9)).'000000000';
            } else {
                $time = substr_replace($time, str_pad(++$mtime, 9, '0', \STR_PAD_LEFT), -9);
            }

            goto randomize;
        } else {
            for ($i = 4; $i > 0 && 0xFFFFF === self::$rand[$i]; --$i) {
                self::$rand[$i] = 0;
            }

            ++self::$rand[$i];
            $time = self::$time;
        }

        if (\PHP_INT_SIZE >= 8) {
            // Pairs of 20-bit random numbers make 40 bits, which is 8 base-32 digits
            return strtr(\sprintf('%010s%08s%08s', base_convert($time, 10, 32), base_convert((string) (self::$rand[1] << 20 | self::$rand[2]), 10, 32), base_convert((string) (self::$rand[3] << 20 | self::$rand[4]), 10, 32)), 'abcdefghijklmnopqrstuv', 'ABCDEFGHJKMNPQRSTVWXYZ');
        }

        return self::timestampToBase32($time).strtr(\sprintf('%04s%04s%04s%04s',
            base_convert(self::$rand[1], 10, 32),
            base_convert(self::$rand[2], 10, 32),
            base_convert(self::$rand[3], 10, 32),
            base_convert(self::$rand[4], 10, 32)
        ), 'abcdefghijklmnopqrstuv', 'ABCDEFGHJKMNPQRSTVWXYZ');
    }

    private static function isValidBase32(string $upperUlid): bool
    {
        return 26 === \strlen($upperUlid) && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $upperUlid);
    }

    /**
     * @param int-mask-of<Ulid::FORMAT_*> $format
     *
     * @return string|false The base32 string or false if the format doesn't match the input
     */
    private static function transformToBase32(string $ulid, int $format): string|false
    {
        $inputUlid = $ulid;
        $fromBase58 = false;

        if (22 === \strlen($ulid) && 22 === strspn($ulid, BinaryUtil::BASE58['']) && $format & self::FORMAT_BASE_58) {
            $ulid = str_pad(BinaryUtil::fromBase($ulid, BinaryUtil::BASE58), 16, "\0", \STR_PAD_LEFT);
            $fromBase58 = true;
        }

        if (16 === \strlen($ulid) && ($format & self::FORMAT_BINARY || $fromBase58 && $format & self::FORMAT_BASE_58)) {
            $ulid = self::binaryToBase32($ulid);
        } elseif (36 === \strlen($ulid) && preg_match('{^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$}Di', $ulid) && $format & self::FORMAT_RFC_4122) {
            $ulid = self::binaryToBase32(hex2bin(str_replace('-', '', $ulid)));
        }

        if ($inputUlid === $ulid && !($format & self::FORMAT_BASE_32)) {
            return false;
        }

        return $ulid;
    }

    /**
     * @param string $time A timestamp in milliseconds since the Unix epoch
     */
    private static function timestampToBase32(string $time): string
    {
        if (\PHP_INT_SIZE >= 8) {
            $time = base_convert($time, 10, 32);
        } else {
            $time = str_pad(bin2hex(BinaryUtil::fromBase($time, BinaryUtil::BASE10)), 12, '0', \STR_PAD_LEFT);
            $time = \sprintf('%s%04s%04s',
                base_convert(substr($time, 0, 2), 16, 32),
                base_convert(substr($time, 2, 5), 16, 32),
                base_convert(substr($time, 7, 5), 16, 32)
            );
        }

        return strtr(\sprintf('%010s', $time), 'abcdefghijklmnopqrstuv', 'ABCDEFGHJKMNPQRSTVWXYZ');
    }

    private static function binaryToBase32(string $ulid): string
    {
        $ulid = bin2hex($ulid);

        if (\PHP_INT_SIZE >= 8) {
            // 15 hex digits make 60 bits, which base_convert() handles exactly and which make 12 base-32 digits
            $ulid = \sprintf('%02s%012s%012s', base_convert(substr($ulid, 0, 2), 16, 32), base_convert(substr($ulid, 2, 15), 16, 32), base_convert(substr($ulid, 17), 16, 32));
        } else {
            $ulid = \sprintf('%02s%04s%04s%04s%04s%04s%04s',
                base_convert(substr($ulid, 0, 2), 16, 32),
                base_convert(substr($ulid, 2, 5), 16, 32),
                base_convert(substr($ulid, 7, 5), 16, 32),
                base_convert(substr($ulid, 12, 5), 16, 32),
                base_convert(substr($ulid, 17, 5), 16, 32),
                base_convert(substr($ulid, 22, 5), 16, 32),
                base_convert(substr($ulid, 27, 5), 16, 32)
            );
        }

        return strtr($ulid, 'abcdefghijklmnopqrstuv', 'ABCDEFGHJKMNPQRSTVWXYZ');
    }
}
