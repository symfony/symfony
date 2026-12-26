<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\ArgumentResolver\EntityValueResolver;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Attribute\WithoutDoctrineFilter;
use Symfony\Bridge\Doctrine\EventListener\WithoutDoctrineFilterAttributeListener;
use Symfony\Bridge\Doctrine\Tests\DoctrineTestHelper;
use Symfony\Bridge\Doctrine\Tests\Fixtures\HiddenNameFilter;
use Symfony\Bridge\Doctrine\Tests\Fixtures\SingleIntIdEntity;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class WithoutDoctrineFilterAttributeListenerTest extends TestCase
{
    private EntityManagerInterface $manager;
    private FilterCollection $filters;
    private ManagerRegistry $registry;
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $config = DoctrineTestHelper::createTestConfiguration();
        $config->addFilter('hidden', HiddenNameFilter::class);
        $config->addFilter('other', HiddenNameFilter::class);

        $this->manager = DoctrineTestHelper::createTestEntityManager($config);
        (new SchemaTool($this->manager))->createSchema([$this->manager->getClassMetadata(SingleIntIdEntity::class)]);
        $this->manager->persist(new SingleIntIdEntity(1, 'secret'));
        $this->manager->flush();
        $this->manager->clear();

        $this->filters = $this->manager->getFilters();
        $this->filters->enable('hidden')->setParameter('name', 'secret');

        $this->registry = $this->createStub(ManagerRegistry::class);
        $this->registry->method('getManager')->willReturn($this->manager);
        $this->registry->method('getManagerForClass')->willReturn($this->manager);

        $this->dispatcher = new EventDispatcher();
    }

    public function testEntityIsHiddenWithoutTheAttribute()
    {
        $this->expectException(NotFoundHttpException::class);

        $this->handle([new WithoutFilterController($this->filters), 'filtered']);
    }

    #[DataProvider('provideControllers')]
    public function testFilterIsSuspendedBeforeTheEntityIsLoadedThenRestored(string $class, string $method)
    {
        $this->assertSame('secret, enabled: ', $this->handle([new $class($this->filters), $method])->getContent());
        $this->assertFilterIsRestored();
    }

    public static function provideControllers(): iterable
    {
        yield 'method' => [WithoutFilterController::class, 'unfiltered'];
        yield 'class' => [WithoutFilterClassController::class, '__invoke'];
        yield 'class and method' => [WithoutFilterClassController::class, 'both'];
    }

    public function testSeveralFiltersAreSuspended()
    {
        $this->filters->enable('other')->setParameter('name', 'secret');

        $this->assertSame('secret, enabled: ', $this->handle([new WithoutFilterController($this->filters), 'several'])->getContent());
        $this->assertFilterIsRestored();
        $this->assertTrue($this->filters->isEnabled('other'));
    }

    public function testDisabledFilterIsNotEnabledAfterTheRequest()
    {
        $this->filters->disable('hidden');

        $this->assertSame('secret, enabled: ', $this->handle([new WithoutFilterController($this->filters), 'unfiltered'])->getContent());
        $this->assertFalse($this->filters->isEnabled('hidden'));
    }

    public function testFilterEnabledAgainByTheControllerIsKept()
    {
        $this->handle([new WithoutFilterController($this->filters), 'enablesAgain']);

        $this->assertTrue($this->filters->isEnabled('hidden'));
        $this->assertSame("'changed'", $this->filters->getFilter('hidden')->getParameter('name'));
    }

    public function testFilterIsRestoredBeforeTheExceptionIsHandled()
    {
        $enabled = null;
        $this->dispatcher->addListener(KernelEvents::EXCEPTION, function (ExceptionEvent $event) use (&$enabled) {
            $enabled = $this->filters->isEnabled('hidden');
            $event->setResponse(new Response($event->getThrowable()->getMessage()));
        });

        $this->assertSame('failure', $this->handle([new WithoutFilterController($this->filters), 'fails'])->getContent());
        $this->assertTrue($enabled);
        $this->assertFilterIsRestored();
    }

    public function testFilterIsRestoredWhenExceptionsAreNotCaught()
    {
        try {
            $this->handle([new WithoutFilterController($this->filters), 'fails'], false);
            $this->fail('An exception should have been thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('failure', $e->getMessage());
        }

        $this->assertFilterIsRestored();
    }

    public function testUnknownFilterThrowsAndRestoresTheOtherOnes()
    {
        try {
            $this->handle([new WithoutFilterController($this->filters), 'unknown'], false);
            $this->fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('The Doctrine filter "missing"', $e->getMessage());
        }

        $this->assertFilterIsRestored();
    }

    public function testSubRequestDoesNotRestoreTheFilterOfItsParent()
    {
        $kernel = $this->createKernel();
        $enabled = null;
        $controller = new WithoutFilterController($this->filters, function () use ($kernel, &$enabled) {
            $kernel->handle($this->createRequest([new WithoutFilterController($this->filters), 'unfiltered']), HttpKernelInterface::SUB_REQUEST);
            $enabled = $this->filters->isEnabled('hidden');
        });

        $kernel->handle($this->createRequest([$controller, 'unfiltered']));

        $this->assertFalse($enabled);
        $this->assertFilterIsRestored();
    }

    public function testSubRequestInheritsTheSuspendedFilter()
    {
        $kernel = $this->createKernel();
        $content = null;
        $controller = new WithoutFilterController($this->filters, function () use ($kernel, &$content) {
            $content = $kernel->handle($this->createRequest([new WithoutFilterController($this->filters), 'filtered']), HttpKernelInterface::SUB_REQUEST)->getContent();
        });

        $kernel->handle($this->createRequest([$controller, 'unfiltered']));

        $this->assertSame('secret, enabled: ', $content);
        $this->assertFilterIsRestored();
    }

    public function testFilterIsSuspendedWhileTheResponseIsStreamed()
    {
        $this->filters->enable('other')->setParameter('name', 'secret');
        $enabled = null;
        $response = $this->handle([new WithoutFilterController($this->filters, function () use (&$enabled) {
            $enabled = array_keys($this->filters->getEnabledFilters());
        }), 'streams']);

        $this->assertNull($enabled);
        $this->assertFilterIsRestored();
        $this->assertTrue($this->filters->isEnabled('other'));

        $response->sendContent();

        $this->assertSame([], $enabled);
        $this->assertFilterIsRestored();
        $this->assertTrue($this->filters->isEnabled('other'));
    }

    public function testFilterIsRestoredWhenStreamingFails()
    {
        $response = $this->handle([new WithoutFilterController($this->filters, static fn () => throw new \RuntimeException('failure')), 'streams']);

        try {
            $response->sendContent();
            $this->fail('An exception should have been thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('failure', $e->getMessage());
        }

        $this->assertFilterIsRestored();
    }

    public function testFilterEnabledAgainByTheControllerIsKeptWhileStreaming()
    {
        $enabled = null;
        $this->handle([new WithoutFilterController($this->filters, function () use (&$enabled) {
            $enabled = $this->filters->isEnabled('hidden');
        }), 'enablesAgainThenStreams'])->sendContent();

        $this->assertTrue($enabled);
        $this->assertTrue($this->filters->isEnabled('hidden'));
    }

    public function testFilterDisabledBeforeStreamingIsNotEnabled()
    {
        $response = $this->handle([new WithoutFilterController($this->filters, static fn () => null), 'streams']);
        $this->filters->disable('hidden');

        $response->sendContent();

        $this->assertFalse($this->filters->isEnabled('hidden'));
    }

    public function testResetRestoresTheFiltersOfUnfinishedRequests()
    {
        $listener = new WithoutDoctrineFilterAttributeListener($this->registry);
        $kernel = $this->createKernel($listener);

        // the kernel does not dispatch any event for errors unless it is told to handle them
        try {
            $kernel->handle($request = $this->createRequest([new WithoutFilterController($this->filters), 'errors']));
            $this->fail('An error should have been thrown.');
        } catch (\TypeError) {
        }

        $this->assertTrue($this->filters->isSuspended('hidden'));

        $listener->reset();

        $this->assertFilterIsRestored();
    }

    public function testFilterOfNamedManager()
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects($this->once())->method('getManager')->with('custom')->willReturn($this->manager);
        $registry->method('getManagerForClass')->willReturn($this->manager);

        $kernel = $this->createKernel(new WithoutDoctrineFilterAttributeListener($registry));

        $this->assertSame('secret, enabled: ', $kernel->handle($this->createRequest([new WithoutFilterController($this->filters), 'namedManager']))->getContent());
        $this->assertFilterIsRestored();
    }

    public function testManagerWithoutFiltersThrows()
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        $kernel = $this->createKernel(new WithoutDoctrineFilterAttributeListener($registry));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires an instance of "Doctrine\ORM\EntityManagerInterface"');

        $kernel->handle($this->createRequest([new WithoutFilterController($this->filters), 'unfiltered']), HttpKernelInterface::MAIN_REQUEST, false);
    }

    private function assertFilterIsRestored(): void
    {
        $this->assertTrue($this->filters->isEnabled('hidden'));
        $this->assertSame("'secret'", $this->filters->getFilter('hidden')->getParameter('name'));
    }

    private function handle(callable $controller, bool $catch = true): Response
    {
        return $this->createKernel()->handle($this->createRequest($controller), HttpKernelInterface::MAIN_REQUEST, $catch);
    }

    private function createRequest(callable $controller): Request
    {
        return new Request(attributes: ['_controller' => $controller, 'id' => 1]);
    }

    private function createKernel(?WithoutDoctrineFilterAttributeListener $listener = null): HttpKernel
    {
        $this->dispatcher->addSubscriber(new ControllerAttributesListener([
            KernelEvents::CONTROLLER => [WithoutDoctrineFilter::class => true],
            KernelEvents::RESPONSE => [WithoutDoctrineFilter::class => true],
            KernelEvents::EXCEPTION => [WithoutDoctrineFilter::class => true],
            KernelEvents::FINISH_REQUEST => [WithoutDoctrineFilter::class => true],
        ]));
        $this->dispatcher->addSubscriber($listener ?? new WithoutDoctrineFilterAttributeListener($this->registry));

        return new HttpKernel($this->dispatcher, new ControllerResolver(), new RequestStack(), new ArgumentResolver(null, [new EntityValueResolver($this->registry)]));
    }
}

class WithoutFilterController
{
    public function __construct(
        private FilterCollection $filters,
        private ?\Closure $callback = null,
    ) {
    }

    public function filtered(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return $this->render($entity);
    }

    #[WithoutDoctrineFilter('hidden')]
    public function unfiltered(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return $this->render($entity);
    }

    #[WithoutDoctrineFilter('hidden')]
    #[WithoutDoctrineFilter('other')]
    public function several(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return $this->render($entity);
    }

    #[WithoutDoctrineFilter('hidden', objectManager: 'custom')]
    public function namedManager(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return $this->render($entity);
    }

    #[WithoutDoctrineFilter('hidden')]
    #[WithoutDoctrineFilter('missing')]
    public function unknown(): Response
    {
        return new Response();
    }

    #[WithoutDoctrineFilter('hidden')]
    public function enablesAgain(): Response
    {
        $this->filters->enable('hidden')->setParameter('name', 'changed');

        return new Response();
    }

    #[WithoutDoctrineFilter('hidden')]
    #[WithoutDoctrineFilter('other')]
    public function streams(): Response
    {
        return new StreamedResponse($this->callback);
    }

    #[WithoutDoctrineFilter('hidden')]
    public function enablesAgainThenStreams(): Response
    {
        $this->filters->enable('hidden')->setParameter('name', 'changed');

        return new StreamedResponse($this->callback);
    }

    #[WithoutDoctrineFilter('hidden')]
    public function fails(): Response
    {
        throw new \RuntimeException('failure');
    }

    #[WithoutDoctrineFilter('hidden')]
    public function errors(): Response
    {
        throw new \TypeError('error');
    }

    private function render(SingleIntIdEntity $entity): Response
    {
        $this->callback?->__invoke();

        return new Response($entity->name.', enabled: '.implode(', ', array_keys($this->filters->getEnabledFilters())));
    }
}

#[WithoutDoctrineFilter('hidden')]
class WithoutFilterClassController
{
    public function __construct(
        private FilterCollection $filters,
    ) {
    }

    public function __invoke(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return new Response($entity->name.', enabled: '.implode(', ', array_keys($this->filters->getEnabledFilters())));
    }

    #[WithoutDoctrineFilter('hidden')]
    public function both(#[MapEntity(id: 'id')] SingleIntIdEntity $entity): Response
    {
        return $this($entity);
    }
}
