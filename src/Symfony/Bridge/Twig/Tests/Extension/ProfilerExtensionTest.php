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
use Symfony\Bridge\Twig\Extension\ProfilerExtension;
use Symfony\Component\Stopwatch\Stopwatch;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\Profiler\Profile;
use Twig\TwigFunction;

class ProfilerExtensionTest extends TestCase
{
    public function testTemplatesAreNotProfiledWhileDisabled()
    {
        $disabled = true;
        $twig = new Environment(new ArrayLoader([
            'first' => '{% block content %}foo{% endblock %}',
            'second' => 'bar',
            'enabling' => '{{ include(enable()) }}{{ include("first") }}',
            'disabling' => '{{ include(disable()) }}{{ include("first") }}',
        ]));
        $twig->addFunction(new TwigFunction('enable', static function () use (&$disabled) {
            $disabled = false;

            return 'second';
        }));
        $twig->addFunction(new TwigFunction('disable', static function () use (&$disabled) {
            $disabled = true;

            return 'second';
        }));
        $twig->addExtension(new ProfilerExtension($profile = new Profile(), $stopwatch = new Stopwatch(), static function () use (&$disabled) { return $disabled; }));

        $this->assertSame('foo', $twig->render('first'));
        $this->assertSame([], $profile->getProfiles());
        $this->assertSame([], $stopwatch->getSectionEvents('__root__'));

        $this->assertSame('barfoo', $twig->render('enabling'));
        $this->assertSame(['second', 'first'], $this->getTemplates($profile));

        $this->assertSame('barfoo', $twig->render('disabling'));
        $this->assertSame('foo', $twig->render('first'));
        $this->assertSame(['second', 'first', 'disabling'], $this->getTemplates($profile));

        $disabled = false;
        $this->assertSame('bar', $twig->render('second'));
        $this->assertSame(['second', 'first', 'disabling', 'second'], $this->getTemplates($profile));
    }

    public function testResetForgetsTheTemplatesThatFailed()
    {
        $twig = new Environment(new ArrayLoader([
            'working' => 'foo',
            'failing' => '{% block content %}{{ foo }}{% endblock %}',
            'parent' => '{{ include("failing") }}',
        ]), ['strict_variables' => true]);
        $extension = new ProfilerExtension($profile = new Profile(), new Stopwatch());
        $twig->addExtension($extension);

        try {
            $twig->render('parent');
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeError) {
        }

        $failedTemplate = \WeakReference::create($profile->getProfiles()[0]);

        $profile->reset();
        $extension->reset();

        $twig->render('working');

        $this->assertCount(1, $profile->getProfiles());
        $this->assertSame('working', $profile->getProfiles()[0]->getTemplate());
        $this->assertNull($failedTemplate->get());
    }

    private function getTemplates(Profile $profile): array
    {
        return \array_map(static fn (Profile $profile) => $profile->getTemplate(), $profile->getProfiles());
    }
}
