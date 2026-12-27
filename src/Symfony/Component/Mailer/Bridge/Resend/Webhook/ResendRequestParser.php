<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Resend\Webhook;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\HeaderRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Bridge\Resend\RemoteEvent\ResendPayloadConverter;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

final class ResendRequestParser extends AbstractRequestParser
{
    private const TIMESTAMP_TOLERANCE = 300;

    public function __construct(
        private readonly ResendPayloadConverter $converter,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Resend sends the events again when the status code is not 200.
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
            new HeaderRequestMatcher([
                'svix-id',
                'svix-timestamp',
                'svix-signature',
            ]),
        ]);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): ?AbstractMailerEvent
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        $this->validateSignature($request->getContent(), $request->headers, $secret);

        $content = $request->toArray();

        if (
            !isset($content['type'])
            || !isset($content['created_at'])
            || !isset($content['data'])
            || !isset($content['data']['created_at'])
            || !isset($content['data']['email_id'])
            || !isset($content['data']['from'])
            || !isset($content['data']['to'])
            || !isset($content['data']['subject'])
        ) {
            throw new RejectWebhookException(406, 'Payload is malformed.');
        }

        try {
            return $this->converter->convert($content);
        } catch (ParseException $e) {
            throw new RejectWebhookException(406, $e->getMessage(), $e);
        }
    }

    private function validateSignature(string $payload, HeaderBag $headers, #[\SensitiveParameter] string $secret): void
    {
        $secret = $this->decodeSecret($secret);
        $messageId = $headers->get('svix-id');
        $messageTimestamp = (int) $headers->get('svix-timestamp');
        $messageSignature = $headers->get('svix-signature');

        if (abs(($this->clock?->now()->getTimestamp() ?? time()) - $messageTimestamp) > self::TIMESTAMP_TOLERANCE) {
            throw new RejectWebhookException(406, 'Timestamp is outside the allowed time window.');
        }

        $signature = $this->sign($secret, $messageId, $messageTimestamp, $payload);
        $expectedSignature = explode(',', $signature, 2)[1];
        $passedSignatures = explode(' ', $messageSignature);
        $signatureFound = false;

        foreach ($passedSignatures as $versionedSignature) {
            [$version, $passedSignature] = explode(',', $versionedSignature, 2) + [1 => ''];

            if ('v1' !== $version) {
                continue;
            }

            if (hash_equals($expectedSignature, $passedSignature)) {
                $signatureFound = true;

                break;
            }
        }

        if (!$signatureFound) {
            throw new RejectWebhookException(406, 'No signatures found matching the expected signature.');
        }
    }

    private function sign(#[\SensitiveParameter] string $secret, string $messageId, int $timestamp, string $payload): string
    {
        $toSign = \sprintf('%s.%s.%s', $messageId, $timestamp, $payload);
        $hash = hash_hmac('sha256', $toSign, $secret);
        $signature = base64_encode(pack('H*', $hash));

        return 'v1,'.$signature;
    }

    private function decodeSecret(#[\SensitiveParameter] string $secret): string
    {
        $prefix = 'whsec_';
        if (str_starts_with($secret, $prefix)) {
            $secret = substr($secret, \strlen($prefix));
        }

        return base64_decode($secret);
    }
}
