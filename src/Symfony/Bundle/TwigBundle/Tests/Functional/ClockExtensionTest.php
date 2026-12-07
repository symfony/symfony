<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bridge\Twig\Extension\ClockExtension;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\TwigBundle\Tests\TestCase;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class ClockExtensionTest extends TestCase
{
    public function testNowAndTodayReadTheClockService()
    {
        $kernel = new class extends ClockExtensionKernel {
            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(static function (ContainerBuilder $container) {
                    self::configure($container);
                });
            }
        };
        $kernel->boot();

        /** @var Environment $twig */
        $twig = $kernel->getContainer()->get('twig_test');

        // the 14th for the clock, already the 15th in the timezone of Twig
        $this->assertSame('2026-03-15T00:30:00+01:00', $twig->createTemplate('{{ now()|date("c") }}')->render());
        $this->assertSame('2026-03-15T00:00:00+01:00', $twig->createTemplate('{{ today()|date("c") }}')->render());

        $kernel->getContainer()->get('clock_test')->sleep(3600);

        $this->assertSame('2026-03-15T01:30:00+01:00', $twig->createTemplate('{{ now()|date("c") }}')->render());
    }

    public function testFunctionsOfTheApplicationTakePrecedence()
    {
        $kernel = new class extends ClockExtensionKernel {
            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(static function (ContainerBuilder $container) {
                    self::configure($container);
                    $container->register(ApplicationTodayExtension::class, ApplicationTodayExtension::class)
                        ->setAutoconfigured(true);
                });
            }
        };
        $kernel->boot();

        /** @var Environment $twig */
        $twig = $kernel->getContainer()->get('twig_test');

        $this->assertSame('today of the application', $twig->createTemplate('{{ today() }}')->render());
        $this->assertSame('2026-03-15T00:30:00+01:00', $twig->createTemplate('{{ now()|date("c") }}')->render());
    }

    #[Before]
    protected function skipWithoutTheBridgeExtension()
    {
        if (!class_exists(ClockExtension::class)) {
            $this->markTestSkipped('symfony/twig-bridge 8.3 or higher is required.');
        }
    }

    #[Before, After]
    protected function deleteTempDir()
    {
        if (file_exists($dir = sys_get_temp_dir().'/sf_twig-bundle_'.hash('xxh32', __FILE__))) {
            (new Filesystem())->remove($dir);
        }
    }
}

abstract class ClockExtensionKernel extends Kernel
{
    public function __construct()
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle()];
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir().'/sf_twig-bundle_'.hash('xxh32', __FILE__).'/'.Kernel::VERSION.'/ClockExtension';
    }

    protected static function configure(ContainerBuilder $container): void
    {
        $container->setParameter('kernel.secret', 'secret');
        $container->loadFromExtension('twig', ['date' => ['timezone' => 'Europe/Paris']]);
        $container->register('clock', MockClock::class)
            ->setArguments(['2026-03-14 23:30:00', 'UTC']);

        $container->setAlias('clock_test', 'clock')->setPublic(true);
        $container->setAlias('twig_test', 'twig')->setPublic(true);
    }
}

class ApplicationTodayExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('today', static fn (): string => 'today of the application')];
    }
}
