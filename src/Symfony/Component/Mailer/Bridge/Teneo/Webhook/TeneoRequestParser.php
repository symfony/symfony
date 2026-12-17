<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Webhook;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Mailer\Bridge\Teneo\RemoteEvent\TeneoPayloadConverter;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Parses the signed batches of events that Teneo posts, following the Standard Webhooks scheme.
 *
 * A signed batch always yields at least one event: events of a type this bridge does not know come back as a plain RemoteEvent, so that Teneo never counts a valid delivery as failed.
 *
 * @author Bram Van Daele <bram@teneo.be>
 */
final class TeneoRequestParser extends AbstractRequestParser
{
    private const TIMESTAMP_TOLERANCE = 300;

    public function __construct(
        private readonly TeneoPayloadConverter $converter,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new MethodRequestMatcher('POST'),
            new IsJsonRequestMatcher(),
            new HeaderRequestMatcher([
                'webhook-id',
                'webhook-timestamp',
                'webhook-signature',
            ]),
        ]);
    }

    /**
     * @return RemoteEvent[]
     */
    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): array
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        $this->validateSignature($request->getContent(), $request->headers, $secret);

        $content = $request->toArray();

        if (!isset($content['events']) || !\is_array($content['events']) || !array_is_list($content['events']) || !$content['events']) {
            throw new RejectWebhookException(406, 'Payload is malformed.');
        }

        try {
            return array_map(fn ($event): RemoteEvent => $this->converter->convert(\is_array($event) ? $event : []), $content['events']);
        } catch (ParseException $e) {
            throw new RejectWebhookException(406, $e->getMessage(), $e);
        }
    }

    private function validateSignature(string $payload, HeaderBag $headers, #[\SensitiveParameter] string $secret): void
    {
        $key = $this->decodeSecret($secret);
        $id = $headers->get('webhook-id', '');
        $timestamp = $headers->get('webhook-timestamp', '');

        if (!ctype_digit($timestamp)) {
            throw new RejectWebhookException(406, 'Invalid timestamp.');
        }

        if (abs(($this->clock?->now()->getTimestamp() ?? time()) - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            throw new RejectWebhookException(406, 'Timestamp is outside the allowed time window.');
        }

        $expected = 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$payload, $key, true));

        // for a day after a secret is replaced, the header carries a signature for each of the two secrets
        foreach (preg_split('/\s+/', trim($headers->get('webhook-signature', ''))) as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new RejectWebhookException(406, 'No signatures found matching the expected signature.');
    }

    /**
     * The secret is the base64 encoded key, with or without the "whsec_" prefix.
     */
    private function decodeSecret(#[\SensitiveParameter] string $secret): string
    {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);

        if (!$key) {
            throw new InvalidArgumentException('The secret is not a valid base64 encoded key.');
        }

        return $key;
    }
}
