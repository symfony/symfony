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

use Symfony\Bundle\FrameworkBundle\Tests\Functional\Bundle\TestBundle\ConfigureContainer\Greeter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

class ConfigureContainerTest extends AbstractWebTestCase
{
    private static array $kernelOptions = [];

    public function testTheServiceIsReplacedOnTheFirstRequest()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);

        $client->request('GET', '/configure_container');

        $this->assertStringContainsString('<p>fake</p>', $client->getResponse()->getContent());
        $this->assertSame(1, $calls);
    }

    public function testTheServiceIsStillReplacedAfterAReboot()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);

        $client->request('GET', '/configure_container');
        $this->assertStringContainsString('<p>fake</p>', $client->getResponse()->getContent());

        $client->request('GET', '/configure_container');
        $this->assertStringContainsString('<p>fake</p>', $client->getResponse()->getContent());
        $this->assertSame(2, $calls);
    }

    public function testTheServiceIsStillReplacedAfterFollowingALink()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);

        $crawler = $client->request('GET', '/configure_container');
        $client->click($crawler->selectLink('Next')->link());

        $this->assertStringContainsString('<p>fake</p>', $client->getResponse()->getContent());
        $this->assertSame(2, $calls);
    }

    public function testTheConfiguratorIsNotReappliedWhenRebootIsDisabled()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);
        $client->disableReboot();

        $client->request('GET', '/configure_container');
        $client->request('GET', '/configure_container');

        $this->assertStringContainsString('<p>fake</p>', $client->getResponse()->getContent());
        $this->assertSame(1, $calls);
    }

    public function testTheServiceIsReplacedAfterTheKernelIsShutDown()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);
        self::ensureKernelShutdown();

        $greetings = [
            $client->request('GET', '/configure_container')->filter('p')->text(),
            $client->request('GET', '/configure_container')->filter('p')->text(),
            $client->request('GET', '/configure_container')->filter('p')->text(),
        ];

        $this->assertSame(['fake', 'fake', 'fake'], $greetings);
        $this->assertSame(4, $calls);
    }

    public function testTheServiceIsReplacedAfterTheKernelIsShutDownWhenRebootIsDisabled()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);
        $client->disableReboot();
        self::ensureKernelShutdown();

        $greetings = [
            $client->request('GET', '/configure_container')->filter('p')->text(),
            $client->request('GET', '/configure_container')->filter('p')->text(),
        ];

        $this->assertSame(['fake', 'fake'], $greetings);
        $this->assertSame(2, $calls);
    }

    public function testTheConfiguratorRunsOnceWhenTheKernelIsShutDownBetweenRequests()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);
        $client->request('GET', '/configure_container');
        self::ensureKernelShutdown();

        $this->assertSame('fake', $client->request('GET', '/configure_container')->filter('p')->text());
        $this->assertSame(2, $calls);
    }

    public function testTheServiceIsReplacedWhenTheKernelIsBootedOutsideTheClient()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);
        $client->getKernel()->shutdown();
        $client->getKernel()->boot();

        $this->assertSame('fake', $client->request('GET', '/configure_container')->filter('p')->text());
        $this->assertSame(2, $calls);
    }

    public function testTheOptionIsNotForwardedToCreateKernel()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);

        $this->assertArrayNotHasKey('configure_container', self::$kernelOptions);
        $this->assertSame('ConfigureContainer', self::$kernelOptions['test_case']);
        $this->assertSame('fake', $client->getContainer()->get(Greeter::class)->greet());
    }

    public function testANonClosureIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "configure_container" option must be a closure, "string" given.');

        $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => 'not a closure']);
    }

    public function testBootingTheKernelFirstPointsToTheOption()
    {
        self::bootKernel(['test_case' => 'ConfigureContainer']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('To set up services before the requests, use the "configure_container" option instead.');

        $this->createClient(['test_case' => 'ConfigureContainer']);
    }

    public function testInsulatingRequestsIsRejected()
    {
        $calls = 0;
        $client = $this->createClient(['test_case' => 'ConfigureContainer', 'configure_container' => self::greeterConfigurator('fake', $calls)]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot insulate requests when a container configurator is registered, as closures cannot be passed to the insulated process.');

        $client->insulate();
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        self::$kernelOptions = $options;

        return parent::createKernel($options);
    }

    private static function greeterConfigurator(string $greeting, int &$calls): \Closure
    {
        return static function (ContainerInterface $container) use ($greeting, &$calls): void {
            ++$calls;
            $container->set(Greeter::class, new Greeter($greeting));
        };
    }
}
