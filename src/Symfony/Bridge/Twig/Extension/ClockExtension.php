<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Extension;

use Psr\Clock\ClockInterface;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\TwigFunction;

/**
 * Gives templates the current time of the clock the PHP code reads.
 *
 * Twig's date() function and "now"|date read the system time, so they cannot be frozen
 * in tests and can disagree with code that reads the clock.
 *
 * The dates are returned in the timezone Twig is configured with, like date() does:
 * that is the timezone the "date" filter renders them in, and the one that decides
 * when a day starts for today().
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
final class ClockExtension extends AbstractExtension
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('now', $this->now(...), ['needs_environment' => true]),
            new TwigFunction('today', $this->today(...), ['needs_environment' => true]),
        ];
    }

    /**
     * Returns the current time of the clock.
     */
    #[AsTwigFunction('now')]
    public function now(Environment $env): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($env->getExtension(CoreExtension::class)->getTimezone());
    }

    /**
     * Returns the current day of the clock, at midnight.
     */
    #[AsTwigFunction('today')]
    public function today(Environment $env): \DateTimeImmutable
    {
        return $this->now($env)->setTime(0, 0);
    }
}
