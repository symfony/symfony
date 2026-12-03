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
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Command\ExecuteMessageCommand;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class ExecuteMessageCommandTest extends TestCase
{
    #[TestWith(['ExecutableMessage'])]
    #[TestWith([ExecutableMessage::class])]
    public function testHandlesAnAsyncMessageInProcess(string $name)
    {
        $transport = new InMemoryTransport();
        $messages = [];
        $bus = new MessageBus([
            new SendMessageMiddleware(new SendersLocator([ExecutableMessage::class => ['async']], new ServiceLocator(['async' => static fn () => $transport]))),
            new HandleMessageMiddleware(new HandlersLocator([ExecutableMessage::class => [new HandlerDescriptor(static function (ExecutableMessage $message) use (&$messages): void {
                $messages[] = $message->name;
            }, ['from_transport' => 'async'])]])),
        ]);
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);
        $tester = new CommandTester(new ExecuteMessageCommand(new RoutableMessageBus(new ServiceLocator(['command.bus' => static fn () => $bus])), $serializer, [ExecutableMessage::class]));

        $tester->execute(['message' => $name, 'json' => '{"name":"example"}', '--bus' => 'command.bus', '--from-transport' => 'async']);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(['example'], $messages);
        $this->assertSame([], $transport->getSent());
    }
}

class ExecutableMessage
{
    public function __construct(public string $name)
    {
    }
}
