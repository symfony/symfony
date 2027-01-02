<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Command\HandleMessageCommand;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessageEnum;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class HandleMessageCommandTest extends TestCase
{
    #[TestWith(['ExecutableMessage', ExecutableMessage::class])]
    #[TestWith([ExecutableMessage::class, ExecutableMessage::class])]
    #[TestWith([ExecutableMessage::class, ExecutableMessageInterface::class])]
    #[TestWith([ExecutableMessage::class, AbstractExecutableMessage::class])]
    public function testHandlesAnAsyncMessageInProcess(string $name, string $handledType)
    {
        $transport = new InMemoryTransport();
        $messages = [];
        $bus = new MessageBus([
            new SendMessageMiddleware(new SendersLocator([ExecutableMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $transport]))),
            new HandleMessageMiddleware(new HandlersLocator([$handledType => [new HandlerDescriptor(static function (ExecutableMessage $message) use (&$messages): void {
                $messages[] = $message->name;
            }, ['from_transport' => 'async'])]])),
        ]);
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['command.bus' => static fn () => $bus])), $serializer, [$handledType => ['command.bus' => ['async']]]));

        $tester->execute(['message' => $name, 'json' => '{"name":"example"}', '--from-transport' => 'async']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(['example'], $messages);
        $this->assertSame([], $transport->getSent());
    }

    public function testHandlesTheMessageAsCreatedInThisProcess()
    {
        $calls = 0;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([ExecutableMessage::class => [new HandlerDescriptor(static function () use (&$calls) { ++$calls; }, ['sign' => true])]]))]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['default.bus' => static fn () => $bus]), $bus), new Serializer([new ObjectNormalizer()], [new JsonEncoder()]), [ExecutableMessage::class => ['default.bus' => [null]]]));

        $tester->execute(['message' => 'ExecutableMessage', 'json' => '{"name":"example"}']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(1, $calls);
    }

    public function testInstantiatesAMessageWithoutJson()
    {
        $messages = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DefaultedExecutableMessage::class => [new HandlerDescriptor(static function (DefaultedExecutableMessage $message) use (&$messages) { $messages[] = $message->name; })]]))]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['default.bus' => static fn () => $bus]), $bus), null, [DefaultedExecutableMessage::class => ['default.bus' => [null]]]));

        $tester->execute(['message' => 'DefaultedExecutableMessage']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(['default'], $messages);
    }

    #[TestWith([['event.bus' => [null]], [], 'event.bus'])]
    #[TestWith([['event.bus' => [null]], ['--bus' => 'command.bus'], 'command.bus'])]
    #[TestWith([['event.bus' => [null], 'command.bus' => [null]], [], 'command.bus'])]
    #[TestWith([['command.bus' => ['sync'], 'event.bus' => ['async']], ['--from-transport' => 'async'], 'event.bus'])]
    public function testSelectsTheBus(array $handlingBuses, array $options, string $expectedBus)
    {
        $handledBy = [];
        $buses = [];
        foreach (['command.bus', 'event.bus'] as $name) {
            $handler = new HandlerDescriptor(static function () use (&$handledBy, $name) { $handledBy[] = $name; }, ['from_transport' => $handlingBuses[$name][0] ?? null]);
            $buses[$name] = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DefaultedExecutableMessage::class => [$handler]]))]);
        }
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(\array_map(static fn ($bus) => static fn () => $bus, $buses)), $buses['command.bus']), null, [DefaultedExecutableMessage::class => $handlingBuses], 'command.bus'));

        $tester->execute(['message' => 'DefaultedExecutableMessage'] + $options);

        $tester->assertCommandIsSuccessful();
        $this->assertSame([$expectedBus], $handledBy);
    }

    #[TestWith(['DummyMessageEnum'])]
    #[TestWith([DummyMessageEnum::class])]
    public function testHandlesAnEnumFromJson(string $name)
    {
        $messages = [];
        $handler = new HandlerDescriptor(static function (DummyMessageEnum $message) use (&$messages) { $messages[] = $message; });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([DummyMessageEnum::class => [$handler]]))]);
        $serializer = new Serializer([new BackedEnumNormalizer()], [new JsonEncoder()]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['default.bus' => static fn () => $bus])), $serializer, [DummyMessageEnum::class => ['default.bus' => [null]]]));

        $tester->execute(['message' => $name, 'json' => '"a"']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame([DummyMessageEnum::A], $messages);
    }

    public function testAsksForTheBusWhenTheDefaultOneDoesNotHandleTheMessage()
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([]))]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['command.bus' => static fn () => $bus]), $bus), null, [DefaultedExecutableMessage::class => ['event.bus' => [null], 'query.bus' => [null]]], 'command.bus'));

        $this->assertSame(Command::INVALID, $tester->execute(['message' => 'DefaultedExecutableMessage']));
        $this->assertStringContainsString(\sprintf('Message "%s" is not handled by the default bus. Use --bus with one of these buses: "event.bus", "query.bus".', DefaultedExecutableMessage::class), preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    #[TestWith([['message' => 'ExecutableMessage'], 'Message name "ExecutableMessage" is ambiguous.'])]
    #[TestWith([['message' => 'DummyMessageEnum', '--from-transport' => 'other'], 'No handler for message'])]
    #[TestWith([['message' => 'DummyMessageEnum'], 'Provide a JSON payload.'])]
    #[TestWith([['message' => 'Nope'], 'No registered message class matches "Nope". Messages handled through a parent class or an interface need their fully qualified name.'])]
    #[TestWith([['message' => 'ExecutableMessageInterface'], 'No registered message class matches "ExecutableMessageInterface".'])]
    #[TestWith([['message' => 'AbstractExecutableMessage'], 'No registered message class matches "AbstractExecutableMessage".'])]
    #[TestWith([['message' => ExecutableMessage::class], 'requires constructor arguments.'])]
    #[TestWith([['message' => ExecutableMessage::class, 'json' => '{"name":'], 'Could not deserialize message'])]
    public function testRejectsInvalidInput(array $input, string $error)
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([ExecutableMessage::class => [new HandlerDescriptor(static function () {})]]))]);
        $tester = new CommandTester(new HandleMessageCommand(new RoutableMessageBus(new ServiceLocator(['default.bus' => static fn () => $bus]), $bus), new Serializer([new ObjectNormalizer()], [new JsonEncoder()]), [ExecutableMessage::class => ['default.bus' => [null]], DummyMessageEnum::class => ['default.bus' => ['sync']], 'App\Message\ExecutableMessage' => ['default.bus' => [null]], ExecutableMessageInterface::class => ['default.bus' => [null]], AbstractExecutableMessage::class => ['default.bus' => [null]]]));

        $this->assertSame(Command::INVALID, $tester->execute($input));
        $this->assertStringContainsString($error, preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}

interface ExecutableMessageInterface
{
}

abstract class AbstractExecutableMessage
{
}

class ExecutableMessage extends AbstractExecutableMessage implements ExecutableMessageInterface
{
    public function __construct(public string $name)
    {
    }
}

class DefaultedExecutableMessage
{
    public function __construct(public string $name = 'default')
    {
    }
}
