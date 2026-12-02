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

$event = new MailerDeliveryEvent(MailerDeliveryEvent::BOUNCE, '956486994.5286.1795539476305@app.example.com', $events[0]);
$event->setRecipientEmail('bob@example.net');
$event->setReason('550 5.1.1 <bob@example.net>: Recipient address rejected: User unknown');
$event->setDate(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, '2026-12-02T07:52:27Z'));
$event->setMetadata(['event_id' => 'evt_01JDK8Z7Q4M9A1B2C3D4E5F6G9', 'relay_account' => 'orders', 'bounce_category' => 'bad-mailbox', 'bounce_permanent' => true, 'bounce_suppress' => true]);

return [$event];
