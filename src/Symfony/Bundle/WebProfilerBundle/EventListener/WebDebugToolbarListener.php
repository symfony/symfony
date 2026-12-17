<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\EventListener;

use Symfony\Bundle\FullStack;
use Symfony\Bundle\WebProfilerBundle\Csp\ContentSecurityPolicyHandler;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\DataCollector\DumpDataCollector;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * WebDebugToolbarListener injects the Web Debug Toolbar.
 *
 * The onKernelResponse method must be connected to the kernel.response event.
 *
 * The WDT is only injected on well-formed HTML (with a proper </body> tag).
 * This means that the WDT is never included in sub-requests or ESI requests.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
class WebDebugToolbarListener implements EventSubscriberInterface
{
    public const DISABLED = 1;
    public const ENABLED = 2;

    public function __construct(
        private readonly Environment $twig,
        private readonly bool $interceptRedirects = false,
        private int $mode = self::ENABLED,
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
        private readonly string $excludedAjaxPaths = '^/bundles|^/_wdt',
        private readonly ?ContentSecurityPolicyHandler $cspHandler = null,
        private readonly ?DumpDataCollector $dumpDataCollector = null,
        private readonly bool $ajaxReplace = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return self::DISABLED !== $this->mode;
    }

    public function setMode(int $mode): void
    {
        if (self::DISABLED !== $mode && self::ENABLED !== $mode) {
            throw new \InvalidArgumentException(\sprintf('Invalid value provided for mode, use one of "%s::DISABLED" or "%s::ENABLED".', self::class, self::class));
        }

        $this->mode = $mode;
    }

    /**
     * @internal
     */
    public function applyCspNoncesToDumps(ResponseEvent $event): void
    {
        if ($this->cspHandler && $event->isMainRequest() && $this->dumpDataCollector?->getDumpsCount() > 0) {
            $nonces = $this->cspHandler->getNonces($event->getRequest(), $event->getResponse());
            $this->dumpDataCollector->setNonce($nonces['csp_script_nonce'], $nonces['csp_style_nonce']);
        }
    }

    /**
     * @internal
     */
    public function keepFlashesOfInterceptedRedirects(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$this->interceptRedirects || $request->isXmlHttpRequest() || !$response->isRedirect() || !$response->headers->has('Location') || 'html' !== $request->getRequestFormat()) {
            return;
        }

        if ($request->hasSession(true) && ($session = $request->getSession())->isStarted() && ($flashBag = $session->getFlashBag()) instanceof AutoExpireFlashBag) {
            // keep current flashes for one more request if using AutoExpireFlashBag
            foreach ($flashBag->peekAll() as $type => $messages) {
                foreach ($messages as $message) {
                    $flashBag->add($type, $message);
                }
            }
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        $request = $event->getRequest();

        if ($response->headers->has('X-Debug-Token') && null !== $this->urlGenerator) {
            try {
                $response->headers->set(
                    'X-Debug-Token-Link',
                    $this->urlGenerator->generate('_profiler', ['token' => $response->headers->get('X-Debug-Token')], UrlGeneratorInterface::ABSOLUTE_URL)
                );
            } catch (\Exception $e) {
                $response->headers->set('X-Debug-Error', $e::class.': '.preg_replace('/\s+/', ' ', $e->getMessage()));
            }
        }

        if (!$event->isMainRequest()) {
            return;
        }

        $nonces = [];
        if ($this->cspHandler) {
            $nonces = $this->cspHandler->updateResponseHeaders($request, $response);

            if ($this->dumpDataCollector?->getDumpsCount() > 0) {
                $this->dumpDataCollector->setNonce(
                    $nonces['csp_script_nonce'] ?? null,
                    $nonces['csp_style_nonce'] ?? null,
                );
            }
        }

        // do not capture redirects or modify XML HTTP Requests
        if ($request->isXmlHttpRequest()) {
            if (self::ENABLED === $this->mode && $this->ajaxReplace && !$response->headers->has('Symfony-Debug-Toolbar-Replace')) {
                $response->headers->set('Symfony-Debug-Toolbar-Replace', '1');
            }

            return;
        }

        if ($response->headers->has('X-Debug-Token') && $response->isRedirect() && $this->interceptRedirects && 'html' === $request->getRequestFormat() && $response->headers->has('Location')) {
            $content = $this->twig->render('@WebProfiler/Profiler/toolbar_redirect.html.twig', ['location' => $response->headers->get('Location'), 'host' => $request->getSchemeAndHttpHost()]);

            if ($response instanceof StreamedResponse) {
                $response->setCallback(static function () use ($content): void {
                    echo $content;
                });
            } else {
                $response->setContent($content);
            }
            $response->setStatusCode(200);
            $response->headers->remove('Location');
        }

        if ($response->headers->has('X-Debug-Token') && $response instanceof EventStreamResponse) {
            $callback = $response->getCallback();
            $response->setCallback(static function () use ($callback, $response) {
                $response->sendEvent(new ServerEvent(
                    [
                        $response->headers->get('X-Debug-Token') ?? '',
                        $response->headers->get('X-Debug-Token-Link') ?? '',
                    ],
                    'symfony:debug:started',
                ));
                try {
                    $callback();
                } catch (\Throwable $e) {
                    $response->sendEvent(new ServerEvent('error', 'symfony:debug:error'));
                    throw $e;
                } finally {
                    $response->sendEvent(new ServerEvent('-', 'symfony:debug:finished'));
                }
            });
        }

        if (self::DISABLED === $this->mode
            || !$response->headers->has('X-Debug-Token')
            || $response->isRedirection()
            || $response instanceof BinaryFileResponse
            || ($response->headers->has('Content-Type') && !str_contains($response->headers->get('Content-Type') ?? '', 'html'))
            || 'html' !== $request->getRequestFormat()
            || false !== stripos($response->headers->get('Content-Disposition', ''), 'attachment;')
        ) {
            return;
        }

        $this->injectToolbar($response, $request, $nonces);
    }

    /**
     * Injects the web debug toolbar into the given Response.
     */
    protected function injectToolbar(Response $response, Request $request, array $nonces): void
    {
        $debugToken = $response->headers->get('X-Debug-Token');
        // a chunk of a streamed response can start inside a script or a comment, where "<script" is not a tag
        $findScripts = !$response instanceof StreamedResponse;
        $injectToolbar = function (string $buffer) use ($request, $debugToken, $nonces, $findScripts): string {
            if (false !== $pos = strripos($buffer, '</body>')) {
                $toolbar = "\n".str_replace("\n", '', $this->getToolbarHTML($request, $debugToken, $nonces))."\n";
                $scriptPos = $findScripts ? $this->findScriptPosition($buffer) : null;
                $buffer = substr_replace($buffer, $toolbar, $pos, 0);

                if (null !== $scriptPos && $scriptPos < $pos) {
                    $buffer = substr_replace($buffer, $this->getAjaxInterceptorHTML($request, $nonces), $scriptPos, 0);
                }
            }

            return $buffer;
        };

        if (!$response instanceof StreamedResponse) {
            $response->setContent($injectToolbar($response->getContent()));

            return;
        }

        $callback = $response->getCallback();
        $response->setCallback(static function () use ($callback, $injectToolbar): void {
            ob_start($injectToolbar, 8); // length of '</body>'
            try {
                $callback(...\func_get_args());
            } finally {
                ob_end_flush();
            }
        });
    }

    private function getToolbarHTML(Request $request, ?string $debugToken, array $nonces): string
    {
        return $this->twig->render(
            '@WebProfiler/Profiler/toolbar_js.html.twig',
            [
                'full_stack' => class_exists(FullStack::class),
                'excluded_ajax_paths' => $this->excludedAjaxPaths,
                'token' => $debugToken,
                'request' => $request,
                'csp_script_nonce' => $nonces['csp_script_nonce'] ?? null,
                'csp_style_nonce' => $nonces['csp_style_nonce'] ?? null,
            ]
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => [
                // the session listener saves the session
                ['method' => 'keepFlashesOfInterceptedRedirects', 'priority' => -999, 'before' => SessionListener::class],
                // the dump collector can write dumps to the output
                ['method' => 'applyCspNoncesToDumps', 'priority' => -1023, 'before' => ProfilerListener::class],
                // needs the X-Debug-Token header
                ['method' => 'onKernelResponse', 'priority' => -2048, 'after' => ProfilerListener::class],
            ],
        ];
    }

    private function findScriptPosition(string $content): ?int
    {
        $tagPattern = '~<!--.*?(?:--!?>|$)|<![^>]*+>|<(/?)([a-z][a-z0-9:-]*+)(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~is';
        $offset = 0;
        $templateDepth = 0;

        while (preg_match($tagPattern, $content, $matches, \PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $matches[0][1] + \strlen($matches[0][0]);
            if (!isset($matches[2])) {
                continue;
            }

            $name = strtolower($matches[2][0]);
            if ('/' === $matches[1][0]) {
                if ('template' === $name && $templateDepth) {
                    --$templateDepth;
                }

                continue;
            }

            if ('script' === $name && !$templateDepth) {
                return $matches[0][1];
            }

            if ('template' === $name) {
                ++$templateDepth;
            } elseif (\in_array($name, ['script', 'title', 'textarea', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'], true)) {
                if (!preg_match('~</'.$name.'(?=[\s/>])(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i', $content, $matches, \PREG_OFFSET_CAPTURE, $offset)) {
                    return null;
                }

                $offset = $matches[0][1] + \strlen($matches[0][0]);
            }
        }

        return null;
    }

    private function getAjaxInterceptorHTML(Request $request, array $nonces): string
    {
        return str_replace("\n", '', $this->twig->render('@WebProfiler/Profiler/ajax_interceptor.html.twig', [
            'excluded_ajax_paths' => $this->excludedAjaxPaths,
            'request' => $request,
            'csp_script_nonce' => $nonces['csp_script_nonce'] ?? null,
        ]));
    }
}
