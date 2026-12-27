<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Command\RouterMatchCommand;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

class RouterMatchCommandTest extends TestCase
{
    public function testWithMatchPath()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/foo', 'foo'], ['decorated' => false]);

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Route "foo" matches', $tester->getDisplay());
        $this->assertStringContainsString('debug:router called with "foo"', $tester->getDisplay());
    }

    public function testWithNotMatchPath()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/test', 'foo'], ['decorated' => false]);

        $this->assertEquals(1, $ret, 'Returns 1 in case of failure');
        $this->assertStringContainsString('None of the routes match the path "/test"', $tester->getDisplay());
    }

    #[TestWith(['page=products'])]
    #[TestWith(['?page=products'])]
    public function testWithQuery(string $query)
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/products', '--query' => $query], ['decorated' => false]);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('Route "products" matches', $tester->getDisplay());
    }

    public function testWithHeaders()
    {
        $tester = $this->createCommandTester();
        $input = ['path_info' => '/orders', '--query' => 'page=2', '--method' => 'POST', '--host' => 'example.org'];
        $this->assertSame(1, $tester->execute($input));
        $this->assertSame(0, $tester->execute($input + ['--header' => ['Accept: application/json', 'X-Version: api:2']]));
        $this->assertStringContainsString('Route "orders" matches', $tester->getDisplay());
    }

    public function testWithRepeatedHeader()
    {
        $tester = $this->createCommandTester();

        $this->assertSame(0, $tester->execute(['path_info' => '/tags', '--header' => ['X-Tag: a', 'x-tag:b']]));
        $this->assertStringContainsString('Route "tags" matches', $tester->getDisplay());
    }

    #[TestWith(['foo'])]
    #[TestWith(['/foo?page=2'])]
    #[TestWith(['/foo#bar'])]
    public function testHeadersDoNotChangeThePath(string $path)
    {
        $tester = $this->createCommandTester();

        $this->assertSame(1, $tester->execute(['path_info' => $path]));
        $this->assertSame(1, $tester->execute(['path_info' => $path, '--header' => ['Accept: application/json']]));
    }

    #[TestWith(['invalid'])]
    #[TestWith([': value'])]
    public function testInvalidHeader(string $header)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "--header" option expects a header in the form "Name: value", "%s" given.', $header));

        $this->createCommandTester()->execute(['path_info' => '/foo', '--header' => [$header]]);
    }

    public function testWithoutQuery()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['path_info' => '/products'], ['decorated' => false]);

        $this->assertSame(1, $ret);
        $this->assertStringContainsString('None of the routes match the path "/products"', $tester->getDisplay());
    }

    private function createCommandTester(): CommandTester
    {
        $application = new Application();
        $application->addCommand(new RouterMatchCommand($this->getRouter()));
        $application->addCommand(new RouterDebugCommandStub());

        return new CommandTester($application->find('router:match'));
    }

    private function getRouter()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add('foo', new Route('foo'));
        $routeCollection->add('products', (new Route('/products'))->setCondition('context.getQueryString() === "page=products"'));
        $routeCollection->add('orders', (new Route('/orders'))->setCondition('request.headers.get("Accept") == "application/json" and request.headers.get("X-Version") == "api:2" and request.query.get("page") == "2" and request.getHost() == "example.org" and request.isMethod("POST")'));
        $routeCollection->add('tags', (new Route('/tags'))->setCondition('request.headers.get("X-Tag") == "a, b"'));
        $routeCollection->add('home', new Route('/'));
        $requestContext = new RequestContext();
        $router = $this->createStub(RouterInterface::class);
        $router
            ->method('getRouteCollection')
            ->willReturn($routeCollection);
        $router
            ->method('getContext')
            ->willReturn($requestContext);

        return $router;
    }
}

#[AsCommand(name: 'debug:router')]
class RouterDebugCommandStub extends Command
{
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('debug:router called with "%s"', $input->getArgument('name')));

        return 0;
    }
}
