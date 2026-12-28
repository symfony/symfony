<?php

use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;

$events = [];
foreach (['customer@example.org' => 'smtp; 552 5.2.2 mailbox full', 'second@example.org' => 'smtp; 550 5.1.1 user unknown'] as $recipient => $reason) {
    $event = new MailerDeliveryEvent(MailerDeliveryEvent::BOUNCE, 'm.01kx0q6v8b5q2c7m3n4p5r6s7t', json_decode(file_get_contents(str_replace('.php', '.json', __FILE__)), true));
    $event->setDate(new DateTimeImmutable('2026-11-01T21:05:16.000Z'));
    $event->setRecipientEmail($recipient);
    $event->setTags(['invoice']);
    $event->setMetadata(['order_id' => '84412']);
    $event->setReason($reason);
    $events[] = $event;
}

return $events;
