<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;

$events = json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true)['events'];

$event = new MailerEngagementEvent(MailerEngagementEvent::CLICK, '956486994.5286.1795539476304@app.example.com', $events[0]);
$event->setRecipientEmail('anna@example.net');
$event->setDate(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, '2026-12-02T07:53:07Z'));
$event->setMetadata(['event_id' => 'evt_01JDK8Z7Q4M9A1B2C3D4E5F6GJ', 'relay_account' => 'orders']);

return [$event];
