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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Command\RouterDebugCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

#[Group('functional')]
class RouterDebugCommandTest extends AbstractWebTestCase
{
    private Application $application;

    protected function setUp(): void
    {
        $kernel = static::createKernel(['test_case' => 'RouterDebug', 'root_config' => 'config.yml']);
        $this->application = new Application($kernel);
    }

    public function testFirewallColumnIsShownOnlyWhenAListedRouteSpecifiesAFirewall()
    {
        $routes = new RouteCollection();
        $routes->add('cart', new Route('/cart', ['_stateless' => true]));
        $routes->add('item', new Route('/items/{id}', ['_firewall' => 'inventory']));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        $tester = new CommandTester(new RouterDebugCommand($router));
        $tester->execute([]);
        $output = $tester->getDisplay(true);
        $this->assertStringContainsString('Firewall', $output);
        $this->assertMatchesRegularExpression('#/cart\h*$#m', $output);
        $this->assertMatchesRegularExpression('#/items/\{id\}\h+inventory#', $output);

        $tester->execute(['--path-prefix' => '/cart']);
        $this->assertStringNotContainsString('Firewall', $tester->getDisplay());
    }

    public function testPathPrefixMatchesWholeSegments()
    {
        $tester = $this->createCommandTester();
        $this->assertSame(0, $tester->execute(['--path-prefix' => '/session', '--method' => 'GET', '--show-aliases' => true]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('routerdebug_session_welcome', $display);
        $this->assertStringContainsString('routerdebug_session_welcome_name', $display);
        $this->assertStringNotContainsString('routerdebug_session_logout', $display);
        $this->assertStringNotContainsString('my_custom_alias', $display);
        $this->assertStringNotContainsString('routerdebug_test', $display);

        $tester->execute([]);
        $this->assertStringContainsString('routerdebug_test', $tester->getDisplay());
    }

    public function testPathPrefixWithPartialName()
    {
        $tester = $this->createCommandTester();
        $tester->execute(['name' => 'routerdebug', '--path-prefix' => '/session/', '--format' => 'json'], ['interactive' => false]);

        $this->assertSame(['routerdebug_session_welcome', 'routerdebug_session_welcome_name'], array_keys(json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)));
    }

    #[TestWith(['/api/books', ['books', 'book']])]
    #[TestWith(['api/books/', ['books', 'book']])]
    #[TestWith(['/api/doc', ['doc']])]
    #[TestWith(['/api/v2', ['v2']])]
    #[TestWith(['/{_locale}', ['localized']])]
    #[TestWith(['/', ['home', 'books', 'book', 'bookshelves', 'doc', 'v2', 'v2.1', 'localized']])]
    #[TestWith(['/nope', []])]
    public function testPathPrefix(string $prefix, array $expectedRoutes)
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('books', new Route('/api/books{._format}'));
        $routes->add('book', new Route('/api/books/{id}{._format}'));
        $routes->add('bookshelves', new Route('/api/bookshelves'));
        $routes->add('doc', new Route('/api/doc.{_format}'));
        $routes->add('v2', new Route('/api/v2'));
        $routes->add('v2.1', new Route('/api/v2.1'));
        $routes->add('localized', new Route('/{_locale}/api'));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);

        $tester = new CommandTester(new RouterDebugCommand($router));
        $tester->execute(['--path-prefix' => $prefix, '--format' => 'json']);

        $this->assertSame($expectedRoutes, array_keys(json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)));
    }

    public function testPathPrefixExcludesTheNamedRoute()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The route "routerdebug_test" does not exist at or below the path "/session".');

        $this->createCommandTester()->execute(['name' => 'routerdebug_test', '--path-prefix' => '/session']);
    }

    public function testDumpAllRoutes()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute([]);
        $display = $tester->getDisplay();

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('routerdebug_test', $display);
        $this->assertStringContainsString('/test', $display);
        $this->assertStringContainsString('/session', $display);
    }

    public function testDumpOneRoute()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['name' => 'routerdebug_session_welcome']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('routerdebug_session_welcome', $tester->getDisplay());
        $this->assertStringContainsString('/session', $tester->getDisplay());
    }

    public function testSearchMultipleRoutes()
    {
        $tester = $this->createCommandTester();
        $tester->setInputs([3]);
        $ret = $tester->execute(['name' => 'routerdebug'], ['interactive' => true]);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Select one of the matching routes:', $tester->getDisplay());
        $this->assertStringContainsString('routerdebug_test', $tester->getDisplay());
        $this->assertStringContainsString('/test', $tester->getDisplay());
    }

    public function testSearchMultipleRoutesWithoutInteraction()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['name' => 'routerdebug'], ['interactive' => false]);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringNotContainsString('Select one of the matching routes:', $tester->getDisplay());
        $this->assertStringContainsString('routerdebug_session_welcome', $tester->getDisplay());
        $this->assertStringContainsString('/session', $tester->getDisplay());
        $this->assertStringContainsString('routerdebug_session_welcome_name', $tester->getDisplay());
        $this->assertStringContainsString('/session/{name} ', $tester->getDisplay());
        $this->assertStringContainsString('routerdebug_session_logout', $tester->getDisplay());
        $this->assertStringContainsString('/session_logout', $tester->getDisplay());
        $this->assertStringContainsString('routerdebug_test', $tester->getDisplay());
        $this->assertStringContainsString('/test', $tester->getDisplay());
    }

    public function testSearchWithThrow()
    {
        $tester = $this->createCommandTester();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The route "gerard" does not exist.');

        $tester->execute(['name' => 'gerard'], ['interactive' => true]);
    }

    public function testSortRoutesByPath()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['--sort' => 'path']);
        $display = $tester->getDisplay();

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $sessionPos = strpos($display, '/session ');
        $sessionNamePos = strpos($display, '/session/{name}');
        $logoutPos = strpos($display, '/session_logout');
        $testPos = strpos($display, '/test');
        $this->assertLessThan($sessionNamePos, $sessionPos);
        $this->assertLessThan($logoutPos, $sessionNamePos);
        $this->assertLessThan($testPos, $logoutPos);
    }

    public function testSortRoutesByName()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['--sort' => 'name']);
        $display = $tester->getDisplay();

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $logoutPos = strpos($display, 'routerdebug_session_logout');
        $welcomePos = strpos($display, 'routerdebug_session_welcome ');
        $welcomeNamePos = strpos($display, 'routerdebug_session_welcome_name');
        $testPos = strpos($display, 'routerdebug_test');
        $this->assertLessThan($welcomePos, $logoutPos);
        $this->assertLessThan($welcomeNamePos, $welcomePos);
        $this->assertLessThan($testPos, $welcomeNamePos);
    }

    public function testSortRoutesInvalidColumn()
    {
        $tester = $this->createCommandTester();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The sort column "invalid" is not supported');

        $tester->execute(['--sort' => 'invalid']);
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions)
    {
        $tester = new CommandCompletionTester($this->application->get('debug:router'));
        $this->assertSame($expectedSuggestions, $tester->complete($input));
    }

    #[TestWith(['txt'])]
    #[TestWith(['xml'])]
    #[TestWith(['json'])]
    #[TestWith(['md'])]
    public function testShowAliases(string $format)
    {
        $tester = $this->createCommandTester();

        $this->assertSame(0, $tester->execute(['--show-aliases' => true, '--format' => $format]));
        $this->assertStringContainsString('my_custom_alias', $tester->getDisplay());
    }

    public static function provideCompletionSuggestions(): iterable
    {
        yield 'option --format' => [
            ['--format', ''],
            ['txt', 'xml', 'json', 'md'],
        ];

        yield 'option --sort' => [
            ['--sort', ''],
            ['name', 'path', 'method', 'scheme', 'host'],
        ];

        yield 'route_name' => [
            [''],
            [
                'routerdebug_session_welcome',
                'routerdebug_session_welcome_name',
                'routerdebug_session_logout',
                'routerdebug_test',
            ],
        ];
    }

    private function createCommandTester(): CommandTester
    {
        $command = $this->application->get('debug:router');

        return new CommandTester($command);
    }
}
