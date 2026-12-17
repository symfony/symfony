<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Tests\Fixtures\AnEnvelopeStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyCommandHandler;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHandlerWithStampArgument;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;

class HandlerDescriptorTest extends TestCase
{
    #[DataProvider('provideHandlers')]
    public function testDescriptorNames(callable $handler, ?string $expectedHandlerString)
    {
        $descriptor = new HandlerDescriptor($handler);

        $this->assertStringMatchesFormat($expectedHandlerString, $descriptor->getName());
    }

    public static function provideHandlers(): iterable
    {
        yield [static function (): void {}, 'Closure'];
        yield ['var_dump', 'var_dump'];
        yield [new DummyCommandHandler(), DummyCommandHandler::class.'::__invoke'];
        yield [
            [new DummyCommandHandlerWithSpecificMethod(), 'handle'],
            DummyCommandHandlerWithSpecificMethod::class.'::handle',
        ];
        yield [\Closure::fromCallable(static function (): void {}), 'Closure'];
        yield [\Closure::fromCallable(new DummyCommandHandler()), DummyCommandHandler::class.'::__invoke'];
        yield [\Closure::bind(\Closure::fromCallable(function (): void { \assert(null !== $this); }), new \stdClass()), 'Closure'];
        yield [new class {
            public function __invoke()
            {
            }
        }, 'class@anonymous%sHandlerDescriptorTest.php%s::__invoke'];
    }

    public function testTheAliasIsPartOfTheName()
    {
        $descriptor = new HandlerDescriptor(new DummyCommandHandler(), ['alias' => 'handler_a']);

        $this->assertSame(DummyCommandHandler::class.'::__invoke@handler_a', $descriptor->getName());
    }

    public function testGetOptions()
    {
        $options = ['option1' => 'value1', 'option2' => 'value2'];
        $descriptor = new HandlerDescriptor(static function (): void {}, $options);

        $this->assertSame($options, $descriptor->getOptions());
    }

    public function testStampParameters()
    {
        $descriptor = new HandlerDescriptor(static function (DummyMessage $message, Envelope $envelope, AnEnvelopeStamp $stamp, ?AnEnvelopeStamp $nullable, ?AnEnvelopeStamp $optional = null, AnEnvelopeStamp $withDefault = new AnEnvelopeStamp(), ?Acknowledger $ack = null, string $other = '', AnEnvelopeStamp ...$variadic): void {});

        $this->assertSame([
            'envelope' => [Envelope::class, false, false, 1],
            'stamp' => [AnEnvelopeStamp::class, false, false, 2],
            'nullable' => [AnEnvelopeStamp::class, true, false, 3],
            'optional' => [AnEnvelopeStamp::class, true, true, 4],
            'withDefault' => [AnEnvelopeStamp::class, false, true, 5],
        ], $descriptor->getStampParameters());
    }

    public function testStampParametersOfAnInvokableHandler()
    {
        $descriptor = new HandlerDescriptor(new DummyHandlerWithStampArgument());

        $this->assertSame(['stamp' => [AnEnvelopeStamp::class, false, false, 1]], $descriptor->getStampParameters());
    }

    public function testTheMessageParameterIsNotAStampParameter()
    {
        $descriptor = new HandlerDescriptor(static function (AnEnvelopeStamp $message, AnEnvelopeStamp $stamp): void {});

        $this->assertSame(['stamp' => [AnEnvelopeStamp::class, false, false, 1]], $descriptor->getStampParameters());
    }

    public function testHandlersWithoutStampParameters()
    {
        $this->assertSame([], (new HandlerDescriptor(new DummyCommandHandler()))->getStampParameters());
        $this->assertSame([], (new HandlerDescriptor('var_dump'))->getStampParameters());
        $this->assertSame([], (new HandlerDescriptor(static function (DummyMessage $message, ?Acknowledger $ack = null): void {}))->getStampParameters());
    }
}

class DummyCommandHandlerWithSpecificMethod
{
    public function handle(): void
    {
    }
}

// @php-cs-fixer-ignore static_lambda Lambda explicitly binded to an object, cannot be static
