<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Internal;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 */
final class RequestObservation
{
    private const INFO = ['http_code', 'redirect_count', 'retry_count', 'total_time', 'namelookup_time', 'connect_time', 'starttransfer_time', 'size_upload', 'size_download'];

    public function __construct(
        private ?\Closure $callback,
    ) {
    }

    /**
     * @param 'completed'|'canceled'|'failed' $outcome
     */
    public function finish(string $outcome, ?ResponseInterface $response = null): void
    {
        if (null === $callback = $this->callback) {
            return;
        }

        $this->callback = null;

        try {
            $info = [];
            $stats = $response?->getInfo();
            foreach (self::INFO as $key) {
                $value = $stats[$key] ?? null;
                if (\is_int($value) || \is_float($value)) {
                    $info[$key] = $value;
                }
            }

            $callback($outcome, $info);
        } catch (\Throwable) {
            // Instrumentation must not interrupt the request.
        }
    }
}
