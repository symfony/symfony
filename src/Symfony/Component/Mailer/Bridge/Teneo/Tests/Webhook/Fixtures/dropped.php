<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;

$events = json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true)['events'];

$event = new MailerDeliveryEvent(MailerDeliveryEvent::DROPPED, '956486994.5288.1795539476307@app.example.com', $events[0]);
$event->setRecipientEmail('dave@example.net');
$event->setReason('recipient_blocked');
$event->setDate(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, '2026-12-02T07:52:29Z'));
$event->setMetadata(['event_id' => 'evt_01JDK8Z7Q4M9A1B2C3D4E5F6GB', 'relay_account' => 'orders']);

return [$event];
