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

$event = new MailerEngagementEvent(MailerEngagementEvent::SPAM, '956486994.5289.1795539476308@app.example.com', $events[0]);
$event->setDate(DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, '2026-12-02T07:52:30Z'));
$event->setMetadata(['X-Order-Id' => '4822', 'event_id' => 'evt_01JDK8Z7Q4M9A1B2C3D4E5F6GC', 'customer' => 'c-1043']);
$event->setTags(['order']);

return [$event];
