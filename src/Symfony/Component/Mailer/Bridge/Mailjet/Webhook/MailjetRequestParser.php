<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailjet\Webhook;

use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Bridge\Mailjet\RemoteEvent\MailjetPayloadConverter;
use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

final class MailjetRequestParser extends AbstractRequestParser
{
    public function __construct(
        private readonly MailjetPayloadConverter $converter,
    ) {
    }

    /**
     * Mailjet sends the events again when the status code is not 200.
     */
    public function createSuccessfulResponse(?Request $request = null): Response
    {
        return new Response();
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new MethodRequestMatcher('POST'),
            new IsJsonRequestMatcher(),
        ]);
    }

    /**
     * @return AbstractMailerEvent|AbstractMailerEvent[]
     */
    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): AbstractMailerEvent|array
    {
        if ($secret && !hash_equals('Basic '.base64_encode($secret), $request->headers->get('Authorization', ''))) {
            throw new RejectWebhookException(403, 'Invalid credentials.');
        }

        $payload = $request->toArray();
        // Mailjet sends a list when the "Group events" option is enabled
        $isGroup = array_is_list($payload);
        $events = [];
        $exception = null;

        foreach ($isGroup ? $payload : [$payload] as $event) {
            if (!isset($event['event'])) {
                throw new RejectWebhookException(406, 'Payload is malformed.');
            }

            try {
                $events[] = $this->converter->convert($event);
            } catch (ParseException $e) {
                $exception ??= $e;
            }
        }

        if (!$events) {
            throw new RejectWebhookException(406, $exception?->getMessage() ?? 'Payload is malformed.', $exception);
        }

        return $isGroup ? $events : $events[0];
    }
}
