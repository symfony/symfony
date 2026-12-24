<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sendgrid\Transport;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Bridge\Sendgrid\Header\SuppressionGroupHeader;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * @author Kevin Verschaeve
 */
class SendgridSmtpTransport extends EsmtpTransport
{
    public function __construct(#[\SensitiveParameter] string $key, ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null, private ?string $region = null)
    {
        $host = 'smtp.sendgrid.net';

        if (null !== $region && 'global' !== $region) {
            $host = \sprintf('smtp.%s.sendgrid.net', $region);
        }

        parent::__construct($host, 465, true, $dispatcher, $logger);

        $this->setUsername('apikey');
        $this->setPassword($key);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Message) {
            $message = clone $message;
            $this->addSendgridHeaders($message);
        }

        return parent::send($message, $envelope);
    }

    protected function addTrackingHeaders(Headers $headers): void
    {
        if (!$tracking = TrackingHeader::fromHeaders($headers)) {
            return;
        }

        $filters = [];
        if (null !== $tracking->getOpens()) {
            $filters['opentrack']['settings']['enable'] = (int) $tracking->getOpens();
        }
        if (null !== $tracking->getClicks()) {
            $filters['clicktrack']['settings'] = ['enable' => (int) $tracking->getClicks(), 'enable_text' => $tracking->getClicks()];
        }

        $payload = $headers->has('X-SMTPAPI') ? json_decode($headers->get('X-SMTPAPI')->getBody()) : new \stdClass();

        if ($filters && $payload instanceof \stdClass) {
            // the filters of an explicit X-SMTPAPI header win over the generated ones
            $payload->filters = (object) ((array) ($payload->filters ?? []) + $filters);
            $headers->remove('X-SMTPAPI');
            $headers->addTextHeader('X-SMTPAPI', json_encode($payload, \JSON_UNESCAPED_SLASHES));
        }

        $headers->remove(TrackingHeader::NAME);
    }

    private function addSendgridHeaders(Message $message): void
    {
        $headers = $message->getHeaders();

        // an explicit X-SMTPAPI header wins over the generated one
        if ($headers->has('X-SMTPAPI')) {
            return;
        }

        $payload = [];
        foreach ($headers->all() as $header) {
            if ($header instanceof SuppressionGroupHeader) {
                $payload['asm'] = [
                    'group_id' => $header->getGroupId(),
                ];

                if ($groupsToDisplay = $header->getGroupsToDisplay()) {
                    $payload['asm']['groups_to_display'] = $groupsToDisplay;
                }
            }
        }

        if (!$payload) {
            return;
        }

        $headers->addTextHeader('X-SMTPAPI', json_encode($payload, \JSON_UNESCAPED_SLASHES));
        $headers->remove('X-Sendgrid-SuppressionGroup');
    }
}
