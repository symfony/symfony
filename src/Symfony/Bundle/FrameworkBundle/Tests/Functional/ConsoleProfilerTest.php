<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Form\Extension\DataCollector\EventListener\DataCollectorListener;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Serializer\Debug\TraceableSerializer;
use Symfony\Component\Translation\DataCollectorTranslator;

class ConsoleProfilerTest extends AbstractWebTestCase
{
    protected function setUp(): void
    {
        static::bootKernel(['test_case' => 'ConsoleProfiler', 'debug' => true]);
        static::getContainer()->get('public_profiler')->purge();
    }

    public function testProfileCommandDisabledByListener()
    {
        $application = $this->createApplication();
        $this->stopCommandWith(static fn (ConsoleCommandEvent $event) => $event->disableCommand());

        $exitCode = $application->run(new ArrayInput(['command' => 'app:profiled', 'name' => 'Fabien', '--profile' => true]), new NullOutput());

        $this->assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $exitCode);

        $profile = $this->loadProfile();

        $this->assertStringContainsString('app:profiled', $profile->getUrl());
        $this->assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $profile->getStatusCode());
        $this->assertSame('Fabien', $profile->getCollector('command')->getArguments()['name']->getValue());
    }

    public function testProfileCommandStoppedByThrowingListener()
    {
        $application = $this->createApplication();
        $this->stopCommandWith(static fn () => throw new \RuntimeException('Access denied.'));

        try {
            $application->run(new ArrayInput(['command' => 'app:profiled', 'name' => 'Fabien', '--profile' => true]), new NullOutput());
            $this->fail('The listener should have stopped the command.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Access denied.', $e->getMessage());
        }

        $profile = $this->loadProfile();

        $this->assertSame(1, $profile->getStatusCode());
        $this->assertSame('Fabien', $profile->getCollector('command')->getArguments()['name']->getValue());
        $this->assertTrue($profile->getCollector('exception')->hasException());
    }

    public function testProfileCommandThatRuns()
    {
        $application = $this->createApplication();

        $exitCode = $application->run(new ArrayInput(['command' => 'app:profiled', 'name' => 'Fabien', '--profile' => true]), new NullOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);

        $profile = $this->loadProfile();

        $this->assertSame(Command::SUCCESS, $profile->getStatusCode());
        $this->assertSame('Fabien', $profile->getCollector('command')->getArguments()['name']->getValue());
    }

    public function testProfileSubCommandFromNonProfiledParentCommand()
    {
        $application = $this->createApplication();

        $parent = new Command('app:parent');
        $parent->setCode(static fn (): int => $application->run(new ArrayInput(['command' => 'app:profiled', 'name' => 'Fabien', '--profile' => true]), new NullOutput()));
        $application->addCommand($parent);

        $exitCode = $application->run(new ArrayInput(['command' => 'app:parent']), new NullOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);

        $profile = $this->loadProfile();

        $this->assertStringContainsString('app:profiled', $profile->getUrl());
        $this->assertSame(Command::SUCCESS, $profile->getStatusCode());
        $this->assertSame('Fabien', $profile->getCollector('command')->getArguments()['name']->getValue());
    }

    public function testProfileParentCommandWhenNestedUnknownCommandFails()
    {
        $application = $this->createApplication();

        $parent = new Command('app:parent');
        $parent->setCode(static function () use ($application): int {
            try {
                $application->run(new ArrayInput(['command' => 'app:missing']), new NullOutput());
            } catch (CommandNotFoundException) {
            }

            return Command::SUCCESS;
        });
        $application->addCommand($parent);

        $exitCode = $application->run(new ArrayInput(['command' => 'app:parent', '--profile' => true]), new NullOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);

        $profile = $this->loadProfile();

        $this->assertStringContainsString('app:parent', $profile->getUrl());
        $this->assertSame(Command::SUCCESS, $profile->getStatusCode());
        $this->assertFalse($profile->getCollector('exception')->hasException());
    }

    public function testProfileParentCommandWhenNonProfiledSubCommandFails()
    {
        $application = $this->createApplication();

        $failing = new Command('app:failing');
        $failing->setCode(static fn (): int => throw new \RuntimeException('Sub-command failed.'));
        $application->addCommand($failing);

        $parent = new Command('app:parent');
        $parent->setCode(static function () use ($application): int {
            try {
                $application->run(new ArrayInput(['command' => 'app:failing']), new NullOutput());
            } catch (\RuntimeException) {
            }

            return Command::SUCCESS;
        });
        $application->addCommand($parent);

        $exitCode = $application->run(new ArrayInput(['command' => 'app:parent', '--profile' => true]), new NullOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);

        $profile = $this->loadProfile();

        $this->assertStringContainsString('app:parent', $profile->getUrl());
        $this->assertSame(Command::SUCCESS, $profile->getStatusCode());
        $this->assertFalse($profile->getCollector('exception')->hasException());
    }

    public function testProfileNestedProfiledSubCommand()
    {
        $application = $this->createApplication();

        $parent = new Command('app:parent');
        $parent->setCode(static fn (): int => $application->run(new ArrayInput(['command' => 'app:profiled', 'name' => 'Fabien', '--profile' => true]), new NullOutput()));
        $application->addCommand($parent);

        $exitCode = $application->run(new ArrayInput(['command' => 'app:parent', '--profile' => true]), new NullOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);

        $profiler = static::getContainer()->get('public_profiler');
        $tokens = $profiler->find('', '', 5, '', '', '');

        $this->assertCount(2, $tokens);

        $profiles = \array_map(static fn (array $t): Profile => $profiler->loadProfile($t['token']), $tokens);
        $parentProfile = current(array_filter($profiles, static fn (Profile $p): bool => null === $p->getParent()));
        $childProfile = current(array_filter($profiles, static fn (Profile $p): bool => null !== $p->getParent()));

        $this->assertInstanceOf(Profile::class, $parentProfile);
        $this->assertInstanceOf(Profile::class, $childProfile);
        $this->assertSame($parentProfile->getToken(), $childProfile->getParentToken());
        $this->assertStringContainsString('app:parent', $parentProfile->getUrl());
        $this->assertStringContainsString('app:profiled', $childProfile->getUrl());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDataIsCollectedOnlyWhenTheCommandIsProfiled(bool $profile)
    {
        foreach ([DataCollectorListener::class, TraceableSerializer::class, DataCollectorTranslator::class] as $class) {
            if (!property_exists($class, 'disabled')) {
                $this->markTestSkipped('The installed versions of symfony/form, symfony/serializer and symfony/translation collect data when the profiler is disabled.');
            }
        }

        // the state of the profiler comes from the command line as long as the profiler is not instantiated
        static::bootKernel(['test_case' => 'ConsoleProfiler', 'debug' => true]);
        $container = static::getContainer();
        $application = $this->createApplication();

        $command = new Command('app:collected');
        $command->setCode(static function () use ($container): int {
            $container->get('public_serializer')->serialize(['foo'], 'json');
            $container->get('translator')->trans('foo');
            $container->get('public_form_factory')->createNamed('foo')->submit([]);

            return Command::SUCCESS;
        });
        $application->addCommand($command);

        $app = $GLOBALS['app'] ?? null;
        $argv = $_SERVER['argv'];
        $GLOBALS['app'] = $application;
        $_SERVER['argv'] = $profile ? ['console', 'app:collected', '--profile'] : ['console', 'app:collected'];

        try {
            $application->run(new ArgvInput(), new NullOutput());
        } finally {
            $GLOBALS['app'] = $app;
            $_SERVER['argv'] = $argv;
        }

        $container->get('serializer.data_collector')->lateCollect();

        $this->assertSame((int) $profile, $container->get('serializer.data_collector')->getHandledCount());
        $this->assertCount((int) $profile, $container->get('data_collector.form')->getData()['forms']);
        $this->assertSame($profile, [] !== $container->get('translator.data_collector')->getCollectedMessages());
    }

    private function createApplication(): Application
    {
        $command = new Command('app:profiled');
        $command->addArgument('name', InputArgument::REQUIRED);
        $command->setCode(static fn (): int => Command::SUCCESS);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommand($command);

        return $application;
    }

    private function stopCommandWith(callable $listener): void
    {
        static::getContainer()->get('event_dispatcher')->addListener(ConsoleEvents::COMMAND, $listener);
    }

    private function loadProfile(): Profile
    {
        $profiler = static::getContainer()->get('public_profiler');
        $tokens = $profiler->find('', '', 2, '', '', '');

        $this->assertCount(1, $tokens);

        return $profiler->loadProfile($tokens[0]['token']);
    }
}
