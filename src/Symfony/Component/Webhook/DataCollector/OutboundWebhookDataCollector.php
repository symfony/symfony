<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\DataCollector;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\Webhook\Server\TraceableTransport;

/**
 * Collects the webhooks that were sent during a request, including the ones sent after the response.
 *
 * @final
 */
class OutboundWebhookDataCollector extends DataCollector implements LateDataCollectorInterface
{
    public function __construct(
        private readonly TraceableTransport $transport,
    ) {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
    }

    public function lateCollect(): void
    {
        $attempts = [];
        foreach ($this->transport->getSentWebhooks() as $message) {
            $event = $message->getEvent();
            $attempts[] = [
                'name' => $event->getName(),
                'id' => $event->getId(),
                'host' => parse_url($message->getSubscriber()->getUrl(), \PHP_URL_HOST) ?: null,
            ];
        }

        $this->data = ['attempts' => $attempts];
    }

    public function getName(): string
    {
        return 'outbound_webhook';
    }

    /**
     * @return list<array{name: string, id: string, host: ?string}>
     */
    public function getAttempts(): array
    {
        return $this->data['attempts'] ?? [];
    }
}
