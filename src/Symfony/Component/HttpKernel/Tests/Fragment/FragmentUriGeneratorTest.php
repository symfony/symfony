<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\Fragment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Symfony\Component\HttpKernel\Fragment\FragmentUriGenerator;

class FragmentUriGeneratorTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testSignedUriDoesNotChangeEverySecond()
    {
        $clock = self::mockTime('2026-01-01 00:00:00 UTC');
        $generator = new FragmentUriGenerator('/_fragment', new UriSigner('foo', '_hash', '_expiration', new Clock()));

        $uri = $this->generate($generator);
        $clock->sleep(1);

        $this->assertSame($uri, $this->generate($generator));
    }

    #[DataProvider('provideIntervals')]
    public function testExpirationIsNotShorterThanTheInterval(string $now, string $interval)
    {
        self::mockTime($now);
        $generator = new FragmentUriGenerator('/_fragment', new UriSigner('foo', '_hash', '_expiration', new Clock()), null, new \DateInterval($interval));

        $expiration = $this->getExpiration($this->generate($generator));
        $minimum = (new \DateTimeImmutable($now))->add(new \DateInterval($interval))->getTimestamp();

        $this->assertGreaterThanOrEqual($minimum, $expiration);
        $this->assertLessThan($minimum + (new \DateTimeImmutable('@0'))->add(new \DateInterval($interval))->getTimestamp(), $expiration);
    }

    public static function provideIntervals(): iterable
    {
        yield ['2026-01-01 00:00:00 UTC', 'PT1H'];
        yield ['2026-01-01 00:00:01 UTC', 'PT1H'];
        yield ['2026-01-01 00:59:59 UTC', 'PT1H'];
        yield ['2019-12-30 00:00:00 UTC', 'P5Y'];
        yield ['2027-12-18 00:00:00 UTC', 'P1Y'];
        yield ['2026-07-16 00:00:00 UTC', 'P2M'];
    }

    public function testSignedUriChangesOncePerInterval()
    {
        $generator = new FragmentUriGenerator('/_fragment', new UriSigner('foo', '_hash', '_expiration', new Clock()), null, new \DateInterval('PT1H'));

        self::mockTime('2026-01-01 00:00:01 UTC');
        $first = $this->generate($generator);
        self::mockTime('2026-01-01 01:00:00 UTC');
        $this->assertSame($first, $this->generate($generator));
        self::mockTime('2026-01-01 01:00:01 UTC');
        $this->assertNotSame($first, $this->generate($generator));
    }

    public function testSignedUriIsValidForASignerOnTheGlobalClock()
    {
        self::mockTime('+1 day');
        $signer = new UriSigner('foo', '_hash', '_expiration', new Clock());
        $generator = new FragmentUriGenerator('/_fragment', $signer, null, new \DateInterval('PT1H'));

        $this->assertTrue($signer->check($this->generate($generator, true)));
    }

    public function testAbsoluteExpirationIsKept()
    {
        $generator = new FragmentUriGenerator('/_fragment', new UriSigner('foo', '_hash', '_expiration', new Clock()), null, 1767225700);

        $this->assertSame(1767225700, $this->getExpiration($this->generate($generator)));
    }

    public function testEmptyIntervalIsKept()
    {
        self::mockTime('2026-01-01 00:00:00 UTC');
        $generator = new FragmentUriGenerator('/_fragment', new UriSigner('foo', '_hash', '_expiration', new Clock()), null, new \DateInterval('PT0S'));

        $this->assertSame(1767225600, $this->getExpiration($this->generate($generator)));
    }

    #[DataProvider('provideIntervalsTooLongToBeRounded')]
    public function testIntervalTooLongToBeRoundedIsKept(string $interval)
    {
        self::mockTime('2026-01-01 00:00:00 UTC');
        $signer = new UriSigner('foo', '_hash', '_expiration', new Clock());
        $generator = new FragmentUriGenerator('/_fragment', $signer, null, new \DateInterval($interval));

        $this->assertSame($signer->sign('http://localhost/_fragment?_path=_format%3Dhtml%26_locale%3Den%26_controller%3Dmain_controller', new \DateInterval($interval)), $this->generate($generator, true));
    }

    public static function provideIntervalsTooLongToBeRounded(): iterable
    {
        yield ['P200000000000Y'];
        yield ['P292277024596Y'];
    }

    private function generate(FragmentUriGenerator $generator, bool $absolute = false): string
    {
        return $generator->generate(new ControllerReference('main_controller'), Request::create('/'), $absolute);
    }

    private function getExpiration(string $uri): int
    {
        parse_str(parse_url($uri, \PHP_URL_QUERY), $query);

        return (int) $query['_expiration'];
    }
}
