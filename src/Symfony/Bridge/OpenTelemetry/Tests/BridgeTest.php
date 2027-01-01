<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\Tests;

use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\OpenTelemetry\HttpClient\TracingHttpClient;
use Symfony\Bridge\OpenTelemetry\HttpKernel\TracingHttpKernel;
use Symfony\Bridge\OpenTelemetry\Messenger\TraceContextStamp;
use Symfony\Bridge\OpenTelemetry\Messenger\TracingMiddleware;
use Symfony\Bridge\OpenTelemetry\Messenger\TracingSender;
use Symfony\Bridge\OpenTelemetry\Monolog\TraceContextProcessor;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class BridgeTest extends TestCase
{
    private InMemoryExporter $exporter;
    private TracerInterface $tracer;
    private MeterInterface $meter;
    private MetricExporter $metrics;
    private ExportingReader $reader;
    private TracerProvider $tracers;
    private MeterProvider $meters;

    protected function setUp(): void
    {
        // OpenTelemetry's system clock requires 64-bit nanosecond timestamps.
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(1);
        Clock::setDefault($clock);

        $this->tracers = TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($this->exporter = new InMemoryExporter()))->build();
        $this->tracer = $this->tracers->getTracer('bridge');
        $this->reader = new ExportingReader($this->metrics = new MetricExporter());
        $this->meters = MeterProvider::builder()->addReader($this->reader)->build();
        $this->meter = $this->meters->getMeter('bridge');
    }

    protected function tearDown(): void
    {
        $this->tracers->shutdown();
        $this->meters->shutdown();
        Clock::reset();
        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testServerPropagatesOnlyTrustedParentsAndCorrelatesLogs()
    {
        $processor = new TraceContextProcessor();
        $record = new LogRecord(new \DateTimeImmutable(), 'test', Level::Info, 'hello');
        $this->assertSame([], $processor($record)->extra);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(static function () use ($processor, $record, &$extra) {
            $extra = $processor($record)->extra;

            return new Response('', 503);
        });
        $request = Request::create('/private?token=secret');
        $request->headers->set('traceparent', '00-11111111111111111111111111111111-2222222222222222-01');
        (new TracingHttpKernel($kernel, $this->tracer, $this->meter))->handle($request);
        (new TracingHttpKernel($kernel, $this->tracer, $this->meter, true))->handle($request);
        [$local, $remote] = $this->exporter->getSpans();
        $this->assertFalse($local->getParentContext()->isValid());
        $this->assertSame('2222222222222222', $remote->getParentSpanId());
        $this->assertSame('11111111111111111111111111111111', $extra['trace_id']);
        $this->assertSame($remote->getSpanId(), $extra['span_id']);
        $this->assertSame(StatusCode::STATUS_ERROR, $remote->getStatus()->getCode());
        $this->assertStringNotContainsString('secret', json_encode($remote->getAttributes()->toArray()));
        $this->assertSame([], $processor($record)->extra);
    }

    public function testMessageCarriesOnlyTheProducerContextAcrossSerialization()
    {
        $sender = $this->createStub(SenderInterface::class);
        $sender->method('send')->willReturnArgument(0);
        $sender = new TracingSender($sender, $this->tracer, $this->meter);
        $envelope = $sender->send(new Envelope(new \stdClass(), [new TraceContextStamp('old')]));
        $this->assertCount(1, $envelope->all(TraceContextStamp::class));
        $serializer = new PhpSerializer();
        $received = $serializer->decode($serializer->encode($envelope));
        $bus = new MessageBus([new TracingMiddleware($this->tracer, $this->meter), new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static function () use (&$handler) {
                $handler = Span::getCurrent()->getContext();
            }],
        ]))]);
        $bus->dispatch($received, [new ReceivedStamp('async')]);
        [$producer, $consumer] = $this->exporter->getSpans();
        $this->assertSame($producer->getSpanId(), $consumer->getParentSpanId());
        $this->assertSame($producer->getTraceId(), $handler->getTraceId());
        $this->assertSame($consumer->getSpanId(), $handler->getSpanId());
        $this->assertTrue($consumer->getParentContext()->isRemote());
        $bus->dispatch(new \stdClass(), [new ReceivedStamp('other'), new TraceContextStamp('bad')]);
        $this->assertNotSame($producer->getTraceId(), $handler->getTraceId());
        $this->reader->collect();
        $this->assertSame(['symfony.messenger.send.duration', 'symfony.messenger.process.duration'], array_column($this->metrics->collect(), 'name'));
    }

    public function testWorkerRestoresAmbientContextEvenOnFailure()
    {
        $middleware = new TracingMiddleware($this->tracer, $this->meter);
        $bus = new MessageBus([$middleware, new HandleMessageMiddleware(new HandlersLocator([
            \stdClass::class => [static fn () => throw new \RuntimeException('private')],
        ]))]);
        $outer = $this->tracer->spanBuilder('ambient')->startSpan();
        $scope = $outer->activate();
        try {
            $bus->dispatch(new \stdClass(), [new ReceivedStamp('async')]);
            $this->fail('The exception must reach the worker.');
        } catch (HandlerFailedException $e) {
            $this->assertSame('private', $e->getPrevious()->getMessage());
            $this->assertSame($outer, Span::getCurrent());
        } finally {
            $scope->detach();
            $outer->end();
        }

        $failed = $this->exporter->getSpans()[0];
        $this->assertFalse($failed->getParentContext()->isValid());
        $this->assertSame(StatusCode::STATUS_ERROR, $failed->getStatus()->getCode());
        $this->assertSame([], $failed->getEvents());
    }

    public function testDispatchAndBatchFlushAreNotConsumerDeliveries()
    {
        $bus = new MessageBus([new TracingMiddleware($this->tracer, $this->meter)]);
        $message = new \stdClass();
        $this->assertSame($message, $bus->dispatch($message)->getMessage());
        $this->assertSame($message, $bus->dispatch($message, [new ReceivedStamp('async'), new FlushBatchHandlersStamp(true)])->getMessage());
        $this->assertSame([], $this->exporter->getSpans());
    }

    public function testSenderFailureEndsTheSpanAndPreservesTheException()
    {
        $sender = $this->createStub(SenderInterface::class);
        $sender->method('send')->willThrowException($exception = new \RuntimeException('private'));
        try {
            (new TracingSender($sender, $this->tracer, $this->meter))->send(new Envelope(new \stdClass()));
            $this->fail('The sender must report the original error.');
        } catch (\RuntimeException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
    }

    public function testUnavailableInstrumentationDoesNotBlockRequests()
    {
        $tracer = $this->createStub(TracerInterface::class);
        $tracer->method('spanBuilder')->willThrowException(new \RuntimeException());
        $meter = $this->createStub(MeterInterface::class);
        $meter->method('createHistogram')->willThrowException(new \RuntimeException());
        $client = new TracingHttpClient(new MockHttpClient(new MockResponse('ok')), $tracer, $meter);

        $this->assertSame('ok', $client->request('GET', '/')->getContent());
    }

    public function testConcurrentRequestsAreLazyAndIndependent()
    {
        $a = new MockResponse('first');
        $b = new MockResponse('second', ['http_code' => 404]);
        $client = new TracingHttpClient(new MockHttpClient([$a, $b]), $this->tracer, $this->meter, ['https://trusted.test']);
        $first = $client->request('GET', 'https://trusted.test/secret?key=private', ['max_redirects' => 0]);
        $second = $client->request('POST', 'https://trusted.test.evil.test/', ['max_redirects' => 0]);
        $this->assertFalse(Span::getCurrent()->getContext()->isValid());
        $this->assertSame([], $this->exporter->getSpans());
        $this->assertSame('second', $second->getContent(false));
        $this->assertSame('first', $first->getContent());
        $this->assertSame('first', $first->getContent());
        $first->cancel();
        $spans = $this->exporter->getSpans();
        $this->assertCount(2, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $this->assertNotSame($spans[0]->getTraceId(), $spans[1]->getTraceId());
        $this->assertStringContainsString($spans[1]->getSpanId(), $a->getRequestOptions()['normalized_headers']['traceparent'][0]);
        $this->assertArrayNotHasKey('traceparent', $b->getRequestOptions()['normalized_headers']);
        $this->assertStringNotContainsString('private', json_encode($spans[1]->getAttributes()->toArray()));
    }

    public function testResumableTimeoutAndCancellation()
    {
        $client = new TracingHttpClient(new MockHttpClient([new MockResponse(['a', '', 'b']), new MockResponse()]), $this->tracer, $this->meter);
        $response = $client->request('GET', '/', ['buffer' => false]);
        $body = '';
        foreach ($client->stream($response) as $chunk) {
            if ($chunk->isTimeout()) {
                break;
            }
            $body .= $chunk->getContent();
        }
        $this->assertSame([], $this->exporter->getSpans());
        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
        }
        $this->assertSame('ab', $body);
        $canceled = $client->request('GET', '/');
        $canceled->cancel();
        $canceled->cancel();
        $this->assertCount(2, $this->exporter->getSpans());
        $this->assertSame('canceled', $this->exporter->getSpans()[1]->getAttributes()->get('symfony.outcome'));
    }

    public function testPropagationRequiresAnOptInAndPreservesApplicationHeaders()
    {
        $redirect = new MockResponse();
        $custom = new MockResponse();
        $default = new MockResponse();
        $client = new TracingHttpClient(new MockHttpClient([$redirect, $custom, $default]), $this->tracer, null, ['https://trusted.test']);
        $url = 'https://trusted.test/';
        $client->request('GET', $url)->getContent();
        $client = $client->withOptions(['max_redirects' => 0]);
        $client->request('GET', $url, ['headers' => ['Traceparent: supplied']])->getContent();
        $client->withOptions(['headers' => ['Traceparent' => 'default']])->request('GET', $url)->getContent();

        $this->assertArrayNotHasKey('traceparent', $redirect->getRequestOptions()['normalized_headers']);
        $this->assertSame(['Traceparent: supplied'], $custom->getRequestOptions()['normalized_headers']['traceparent']);
        $this->assertSame(['Traceparent: default'], $default->getRequestOptions()['normalized_headers']['traceparent']);
    }

    public function testKernelRestoresContextAfterAnExceptionAndIgnoresSubrequests()
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willThrowException($exception = new \RuntimeException('private'));
        $kernel = new TracingHttpKernel($kernel, $this->tracer, $this->meter);
        foreach ([HttpKernelInterface::SUB_REQUEST, HttpKernelInterface::MAIN_REQUEST] as $type) {
            try {
                $kernel->handle(Request::create('/'), $type, false);
                $this->fail('The exception must reach the caller.');
            } catch (\RuntimeException $e) {
                $this->assertSame($exception, $e);
            }
            $this->assertFalse(Span::getCurrent()->getContext()->isValid());
        }

        $this->assertCount(1, $this->exporter->getSpans());
        $this->assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
    }

    public function testRequestFailureAndAbandonmentEndExactlyOnce()
    {
        $client = new TracingHttpClient(new MockHttpClient(static fn () => throw new TransportException('network')), $this->tracer);
        try {
            $client->request('GET', '/');
            $this->fail('Expected a transport error.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('network', $e->getMessage());
        }

        $client = new TracingHttpClient(new MockHttpClient(new MockResponse('unread')), $this->tracer);
        $client->request('GET', '/');

        $spans = $this->exporter->getSpans();
        $this->assertCount(2, $spans);
        $this->assertSame('error', $spans[0]->getAttributes()->get('symfony.outcome'));
        $this->assertSame('canceled', $spans[1]->getAttributes()->get('symfony.outcome'));
    }

    public function testOneSpanAcrossRetriesAndSeparateTransportFailure()
    {
        $inner = new MockHttpClient([new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After: 0']]), new MockResponse('ok')]);
        $client = new TracingHttpClient(new RetryableHttpClient($inner), $this->tracer, $this->meter);
        $this->assertSame('ok', $client->request('GET', '/')->getContent());
        $this->assertSame(2, $inner->getRequestsCount());
        $this->assertCount(1, $this->exporter->getSpans());
        $this->assertSame(1, $this->exporter->getSpans()[0]->getAttributes()->get('symfony.retry_count'));

        $client = new TracingHttpClient(new MockHttpClient(new MockResponse([new TransportException('secret')])), $this->tracer, $this->meter);
        try {
            $client->request('GET', '/')->getContent();
            $this->fail('The transport exception must reach the caller.');
        } catch (TransportExceptionInterface $e) {
            $this->assertSame('secret', $e->getMessage());
        }

        $this->assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[1]->getStatus()->getCode());
        $this->reader->collect();
        $this->assertSame('http.client.request.duration', $this->metrics->collect()[0]->name);
    }
}
