<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\Twig\WebProfilerExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\Exception\UnhandledRemoteEventException;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\DataCollector\InboundWebhookDataCollector;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class InboundWebhookPanelTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(InboundWebhookDataCollector::class)) {
            $this->markTestSkipped('The Webhook component is not installed.');
        }
    }

    public function testPanelSaysWhereTheConsumersRanWhenNoneRanDuringTheRequest()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->onReceived(new WebhookReceivedEvent('github', 'abc', new Request(), [new RemoteEvent('issues', 'id1', ['action' => 'opened'])]));

        $panel = $this->renderPanel($collector);

        $this->assertStringContainsString('<strong>issues</strong> <span class="text-muted">id1</span>', $panel);
        $this->assertStringContainsString('With an asynchronous transport, the consumers run in the worker.', $panel);
    }

    public function testPanelSaysWhenTheParserReturnedNoRemoteEvent()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->onReceived(new WebhookReceivedEvent('twilio', 'abc', new Request(), []));

        $panel = $this->renderPanel($collector);

        $this->assertStringContainsString('None, the request parser returned no remote event to consume.', $panel);
        $this->assertStringNotContainsString('status-error', $panel);
        $this->assertStringNotContainsString('Consumer results', $panel);
    }

    public function testPanelShowsNoConsumerResultsForARejectedDelivery()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->onRejected(new WebhookRejectedEvent('github', 'abc', new Request(), new RejectWebhookException(401, 'The "X-Hub-Signature-256" header is <missing>.')));

        $panel = $this->renderPanel($collector);

        $this->assertStringContainsString('The &quot;X-Hub-Signature-256&quot; header is &lt;missing&gt;.', $panel);
        $this->assertStringNotContainsString('Consumer results', $panel);
    }

    public function testPanelShowsTheConsumerResults()
    {
        $star = new RemoteEvent('star', 'id2', []);
        $collector = new InboundWebhookDataCollector();
        $collector->onUnhandled(new RemoteEventUnhandledEvent('github', $star, new UnhandledRemoteEventException($star)));
        $collector->onReceived(new WebhookReceivedEvent('github', 'abc', new Request(), [$star]));

        $panel = $this->renderPanel($collector);

        $this->assertStringContainsString('<td>The remote event &quot;star&quot; was not handled.</td>', $panel);
        $this->assertStringNotContainsString('the consumers run in the worker', $panel);
    }

    private function renderPanel(InboundWebhookDataCollector $collector): string
    {
        $collector->lateCollect();
        $collector = unserialize(serialize($collector));

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'WebProfiler');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new WebProfilerExtension());

        return $twig
            ->load('@WebProfiler/Collector/inbound_webhook.html.twig')
            ->renderBlock('panel', ['collector' => $collector])
        ;
    }
}
