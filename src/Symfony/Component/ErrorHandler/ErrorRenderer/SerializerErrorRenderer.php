<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ErrorHandler\ErrorRenderer;

use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Formats an exception using Serializer for rendering.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class SerializerErrorRenderer implements ErrorRendererInterface
{
    private readonly string|\Closure $format;
    private readonly ErrorRendererInterface $fallbackErrorRenderer;
    private readonly bool|\Closure $debug;

    /**
     * @param string|callable(FlattenException): string $format The format as a string or a callable that should return it
     *                                                          formats not supported by Request::getMimeTypes() should be given as mime types
     * @param bool|callable                             $debug  The debugging mode as a boolean or a callable that should return it
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        string|callable $format,
        ?ErrorRendererInterface $fallbackErrorRenderer = null,
        bool|callable $debug = false,
    ) {
        $this->format = \is_string($format) ? $format : $format(...);
        $this->fallbackErrorRenderer = $fallbackErrorRenderer ?? new HtmlErrorRenderer();
        $this->debug = \is_bool($debug) ? $debug : $debug(...);
    }

    public function render(\Throwable $exception): FlattenException
    {
        $headers = [];
        $debug = \is_bool($this->debug) ? $this->debug : ($this->debug)($exception);
        if ($debug) {
            $headers['X-Debug-Exception'] = rawurlencode(substr($exception->getMessage(), 0, 2000));
            $headers['X-Debug-Exception-File'] = rawurlencode($exception->getFile()).':'.$exception->getLine();
        }

        $flattenException = FlattenException::createFromThrowable($exception, null, $headers);

        try {
            $format = \is_string($this->format) ? $this->format : ($this->format)($flattenException);
            $format = 'problem' === $format ? 'json' : $format;
            $headers['Content-Type'] = Request::getMimeTypes($format)[0] ?? $format;

            $flattenException->setAsString($content = $this->serializer->serialize($flattenException, $format, [
                'exception' => $exception,
                'debug' => $debug,
            ]));

            if ('json' === $format && \is_array($data = json_decode($content, true)) && isset($data['type'], $data['title'], $data['status'])) {
                $headers['Content-Type'] = 'application/problem+json';
            }
        } catch (NotEncodableValueException) {
            $flattenException = $this->fallbackErrorRenderer->render($exception);
        }

        return $flattenException->setHeaders(self::varyOnAccept($flattenException->getHeaders() + $headers));
    }

    public static function getPreferredFormat(RequestStack $requestStack): \Closure
    {
        return static function () use ($requestStack) {
            if (!$request = $requestStack->getCurrentRequest()) {
                throw new NotEncodableValueException();
            }

            return $request->getPreferredFormat();
        };
    }

    private static function varyOnAccept(array $headers): array
    {
        $vary = [];

        foreach ($headers as $name => $value) {
            if (0 === strcasecmp($name, 'Vary')) {
                array_push($vary, ...(array) $value);
                unset($headers[$name]);
            }
        }

        $vary = preg_split('/[\s,]+/', implode(',', $vary), -1, \PREG_SPLIT_NO_EMPTY);

        if (!array_intersect(['accept', '*'], array_map('strtolower', $vary))) {
            $vary[] = 'Accept';
        }

        $headers['Vary'] = implode(', ', $vary);

        return $headers;
    }
}
