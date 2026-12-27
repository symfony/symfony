<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailtrap\Webhook;

use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Bridge\Mailtrap\RemoteEvent\MailtrapPayloadConverter;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * @author Kevin Bond <kevinbond@gmail.com>
 */
final class MailtrapRequestParser extends AbstractRequestParser
{
    public function __construct(
        private readonly MailtrapPayloadConverter $converter,
    ) {
    }

    /**
     * Mailtrap sends the events again when the status code is not 200.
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

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent|array|null
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        if (!$signature = $request->headers->get('Mailtrap-Signature')) {
            throw new RejectWebhookException(406, 'Signature is required.');
        }

        if (!hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature)) {
            throw new RejectWebhookException(406, 'Signature is wrong.');
        }

        $payload = $request->toArray();

        if (
            !isset($payload['events'][0]['event'])
            || !isset($payload['events'][0]['message_id'])
        ) {
            throw new RejectWebhookException(406, 'Payload is malformed.');
        }

        $events = [];
        $exception = null;
        foreach ($payload['events'] as $event) {
            try {
                $events[] = $this->converter->convert($event);
            } catch (ParseException $e) {
                $exception ??= $e;
            }
        }

        if (!$events) {
            throw new RejectWebhookException(406, $exception->getMessage(), $exception);
        }

        return $events;
    }
}
