<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the "Deprecation", "Sunset" and "Link" headers configured via the "_deprecation" route default.
 *
 * Each header already set by the controller is left untouched; the others are still added.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9745.html
 * @see https://www.rfc-editor.org/rfc/rfc8594.html
 *
 * @author Mohamed Senoussi <lesfootix@gmail.com>
 */
class DeprecationHeaderListener implements EventSubscriberInterface
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $deprecation = $request->attributes->get('_deprecation');

        if (!\is_array($deprecation)) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $route = $request->attributes->get('_route', '');
        $since = self::toDate('since', $deprecation['since'] ?? null, $route);

        if (!$headers->has('Deprecation')) {
            $headers->set('Deprecation', '@'.$since->getTimestamp());
        }

        if (isset($deprecation['sunset']) && !$headers->has('Sunset')) {
            $sunset = self::toDate('sunset', $deprecation['sunset'], $route);
            $headers->set('Sunset', $sunset->setTimezone(new \DateTimeZone('GMT'))->format('D, d M Y H:i:s T'));
        }

        if (isset($deprecation['link']) && !self::hasDeprecationLink($headers->all('Link'))) {
            $link = $deprecation['link'];
            if (\is_string($link) && '' !== $link && !preg_match('/[<>"\r\n]/', $link)) {
                $headers->set('Link', \sprintf('<%s>; rel="deprecation"', $link), false);
            } else {
                $this->logger?->warning('The "Link" header of the deprecation of route "{route}" was not sent: the link must be a non-empty URI without "<", ">", double quotes or line breaks.', ['route' => $route, 'link' => $link]);
            }
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => 'onKernelResponse',
        ];
    }

    /**
     * @param list<string|null> $links
     */
    private static function hasDeprecationLink(array $links): bool
    {
        foreach ($links as $link) {
            if (null !== $link && preg_match('/;\s*rel\s*=\s*"?[^";,]*\bdeprecation\b/i', $link)) {
                return true;
            }
        }

        return false;
    }

    private static function toDate(string $key, mixed $date, string $route): \DateTimeImmutable
    {
        if (!\is_string($date)) {
            throw new \LogicException(\sprintf('The "%s" date of the deprecation of route "%s" must be a string, "%s" given.', $key, $route, get_debug_type($date)));
        }

        try {
            return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            throw new \LogicException(\sprintf('The "%s" date of the deprecation of route "%s" must be a valid date, "%s" given.', $key, $route, $date), 0, $e);
        }
    }
}
