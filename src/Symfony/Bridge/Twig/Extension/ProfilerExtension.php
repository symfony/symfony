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

use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Component\Stopwatch\StopwatchEvent;
use Twig\Extension\ProfilerExtension as BaseProfilerExtension;
use Twig\Profiler\Profile;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class ProfilerExtension extends BaseProfilerExtension
{
    /**
     * @var \SplObjectStorage<Profile, StopwatchEvent>
     */
    private \SplObjectStorage $events;

    /**
     * @var Profile[]
     */
    private array $activeProfiles = [];

    public function __construct(
        Profile $profile,
        private ?Stopwatch $stopwatch = null,
        private ?\Closure $disabled = null,
    ) {
        parent::__construct($profile);

        $this->events = new \SplObjectStorage();
    }

    public function enter(Profile $profile): void
    {
        if ($this->disabled?->__invoke()) {
            return;
        }

        if ($this->stopwatch && $profile->isTemplate()) {
            $this->events[$profile] = $this->stopwatch->start($profile->getName(), 'template');
        }

        $this->activeProfiles[] = $profile;
        parent::enter($profile);
    }

    public function leave(Profile $profile): void
    {
        if (!\in_array($profile, $this->activeProfiles, true)) {
            return;
        }

        array_pop($this->activeProfiles);
        parent::leave($profile);

        if ($this->stopwatch && $profile->isTemplate()) {
            $this->events[$profile]->stop();
            unset($this->events[$profile]);
        }
    }

    public function reset(): void
    {
        // Twig doesn't leave the profiles of the templates that throw
        while ($profile = array_pop($this->activeProfiles)) {
            parent::leave($profile);
        }

        $this->events = new \SplObjectStorage();
    }
}
