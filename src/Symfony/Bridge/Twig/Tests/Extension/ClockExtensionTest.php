<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Extension;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\ClockExtension;
use Symfony\Component\Clock\MockClock;
use Twig\Environment;
use Twig\Extension\CoreExtension;
use Twig\Loader\ArrayLoader;

class ClockExtensionTest extends TestCase
{
    public function testNowReturnsTheTimeOfTheClock()
    {
        $clock = new MockClock('2026-03-14 10:15:30.123456', 'UTC');
        $twig = $this->createEnvironment($clock, 'UTC');

        $this->assertSame('2026-03-14T10:15:30.123456+00:00', $twig->getExtension(ClockExtension::class)->now($twig)->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-03-14 10:15:30', $twig->createTemplate('{{ now()|date("Y-m-d H:i:s") }}')->render());

        $clock->sleep(90);

        $this->assertSame('2026-03-14 10:17:00', $twig->createTemplate('{{ now()|date("Y-m-d H:i:s") }}')->render());
    }

    public function testTodayReturnsMidnightOfTheClock()
    {
        $twig = $this->createEnvironment(new MockClock('2026-03-14 10:15:30.123456', 'UTC'), 'UTC');

        $this->assertSame('2026-03-14T00:00:00.000000+00:00', $twig->getExtension(ClockExtension::class)->today($twig)->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-03-14 00:00:00', $twig->createTemplate('{{ today()|date("Y-m-d H:i:s") }}')->render());
    }

    public function testDatesAreReturnedInTheTimezoneOfTwig()
    {
        // the 14th for the clock, already the 15th where the templates are rendered
        $twig = $this->createEnvironment(new MockClock('2026-03-14 23:30:00', 'UTC'), 'Europe/Paris');
        $extension = $twig->getExtension(ClockExtension::class);

        $this->assertSame('2026-03-15T00:30:00+01:00', $extension->now($twig)->format('c'));
        $this->assertSame('2026-03-15T00:00:00+01:00', $extension->today($twig)->format('c'));
        $this->assertSame('2026-03-15 00:00', $twig->createTemplate('{{ today()|date("Y-m-d H:i") }}')->render());
    }

    public function testDatesFollowTheTimezoneOfTwigWhenItChanges()
    {
        $twig = $this->createEnvironment(new MockClock('2026-03-14 23:30:00', 'UTC'), 'UTC');
        $extension = $twig->getExtension(ClockExtension::class);

        $this->assertSame('2026-03-14T00:00:00+00:00', $extension->today($twig)->format('c'));

        $twig->getExtension(CoreExtension::class)->setTimezone('Asia/Tokyo');

        $this->assertSame('2026-03-15T00:00:00+09:00', $extension->today($twig)->format('c'));
    }

    public function testDatesCompareInTemplates()
    {
        $twig = $this->createEnvironment(new MockClock('2026-03-14 10:15:30', 'UTC'), 'UTC');
        $template = $twig->createTemplate('{{ due < today() ? "overdue" : (due < now() ? "due today" : "open") }}');

        $this->assertSame('overdue', $template->render(['due' => new \DateTimeImmutable('2026-03-13 23:59:59 UTC')]));
        $this->assertSame('due today', $template->render(['due' => new \DateTimeImmutable('2026-03-14 00:00:00 UTC')]));
        $this->assertSame('open', $template->render(['due' => new \DateTimeImmutable('2026-03-14 10:15:31 UTC')]));
    }

    private function createEnvironment(MockClock $clock, string $timezone): Environment
    {
        $twig = new Environment(new ArrayLoader(), ['debug' => true, 'cache' => false, 'autoescape' => 'html', 'optimizations' => 0]);
        $twig->getExtension(CoreExtension::class)->setTimezone($timezone);
        $twig->addExtension(new ClockExtension($clock));

        return $twig;
    }
}
