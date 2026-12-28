<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Webhook;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Mailer\Bridge\Mailway\RemoteEvent\MailwayPayloadConverter;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * @see https://mailway.net/docs/webhooks#verify-signatures
 */
final class MailwayRequestParser extends AbstractRequestParser
{
    private const TIMESTAMP_TOLERANCE = 300;

    public function __construct(
        private readonly MailwayPayloadConverter $converter,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([
            new MethodRequestMatcher('POST'),
            new IsJsonRequestMatcher(),
            new HeaderRequestMatcher('X-Mailway-Signature'),
        ]);
    }

    /**
     * @return non-empty-list<RemoteEvent>
     */
    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): array
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        $this->validateSignature($request, $secret);

        try {
            return $this->converter->convertRecipients($request->toArray());
        } catch (ParseException $e) {
            throw new RejectWebhookException(406, $e->getMessage(), $e);
        }
    }

    /**
     * The header is "t=TIMESTAMP,v1=SIGNATURE", where the signature is the hex HMAC-SHA256 of "TIMESTAMP.BODY" keyed with the secret of the endpoint.
     */
    private function validateSignature(Request $request, #[\SensitiveParameter] string $secret): void
    {
        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $request->headers->get('X-Mailway-Signature')) as $part) {
            [$name, $value] = explode('=', trim($part), 2) + [1 => ''];

            if ('t' === $name) {
                $timestamp = $value;
            } elseif ('v1' === $name) {
                $signatures[] = $value;
            }
        }

        if (!ctype_digit($timestamp)) {
            throw new RejectWebhookException(406, 'Invalid signature.');
        }

        if (abs(($this->clock?->now()->getTimestamp() ?? time()) - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            throw new RejectWebhookException(406, 'Timestamp is outside the allowed time window.');
        }

        $expectedSignature = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expectedSignature, $signature)) {
                return;
            }
        }

        throw new RejectWebhookException(406, 'Invalid signature.');
    }
}
