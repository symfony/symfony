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

class ProfilerExtensionTest extends TestCase
{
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
}
