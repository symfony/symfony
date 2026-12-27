<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

/**
 * Streams each value of an iterable as a separate newline-delimited JSON record.
 */
class StreamedNdjsonResponse extends StreamedResponse
{
    /**
     * @param iterable<mixed>                $data            Records to encode, ignoring their keys
     * @param array<string, string|string[]> $headers         HTTP headers
     * @param int                            $encodingOptions Flags for json_encode()
     */
    public function __construct(iterable $data, int $status = 200, array $headers = [], int $encodingOptions = JsonResponse::DEFAULT_ENCODING_OPTIONS)
    {
        if (\JSON_PRETTY_PRINT & $encodingOptions) {
            throw new \InvalidArgumentException('Cannot use JSON_PRETTY_PRINT because each NDJSON record must fit on one line.');
        }

        parent::__construct(static function () use ($data, $encodingOptions) {
            foreach ($data as $record) {
                echo json_encode($record, $encodingOptions | \JSON_THROW_ON_ERROR), "\n";
            }
        }, $status, $headers);

        if (!$this->headers->has('Content-Type')) {
            $this->headers->set('Content-Type', 'application/x-ndjson');
        }
    }
}
