<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\Internal;

use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * @internal
 */
final class ResponseObserver
{
    private ?Operation $operation = null;

    public function __construct(Operation $operation)
    {
        $this->operation = $operation;
    }

    public function __invoke(ChunkInterface $chunk, AsyncContext $context): \Generator
    {
        try {
            if (!$chunk->isTimeout() && $chunk->isLast()) {
                $status = $context->getInfo('http_code');
                $outcome = $context->getInfo('canceled') ? 'canceled' : (400 <= $status ? 'error' : 'success');
                $retries = $context->getInfo('retry_count');
                $this->operation?->finish($outcome, \is_int($status) ? $status : null, \is_int($retries) ? $retries : null);
                $this->operation = null;
            }
        } catch (TransportExceptionInterface) {
            $this->operation?->finish('error');
            $this->operation = null;
        }

        yield $chunk;
    }

    public function __destruct()
    {
        // Buffer failures may close the response without delivering a terminal chunk.
        $this->operation?->finish('error');
    }
}
