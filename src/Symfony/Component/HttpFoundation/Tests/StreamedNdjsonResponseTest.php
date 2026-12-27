<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedNdjsonResponse;

class StreamedNdjsonResponseTest extends TestCase
{
    public function testWritesEachRecordBeforeReadingTheNext()
    {
        $records = function () {
            yield 'first' => ['id' => 1];
            $this->assertSame("{\"id\":1}\n", ob_get_contents());
            yield 'second' => ['text' => "two\nlines"];
        };

        $response = new StreamedNdjsonResponse($records());
        $this->assertSame('application/x-ndjson', $response->headers->get('Content-Type'));
        ob_start();
        try {
            $response->sendContent();
            $response->sendContent();
            $this->assertSame("{\"id\":1}\n{\"text\":\"two\\nlines\"}\n", ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testCustomHeadersStatusAndEncoding()
    {
        $response = new StreamedNdjsonResponse(['café', null, false, 0], 206, ['content-type' => 'application/vnd.example'], \JSON_UNESCAPED_UNICODE);

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('application/vnd.example', $response->headers->get('Content-Type'));
        $this->expectOutputString("\"café\"\nnull\nfalse\n0\n");
        $response->sendContent();
    }

    public function testEmptyIterableWritesNothing()
    {
        $this->expectOutputString('');
        (new StreamedNdjsonResponse([]))->sendContent();
    }

    public function testInvalidRecordDoesNotWriteAPartialLine()
    {
        $response = new StreamedNdjsonResponse([1, "\xFF", 2]);

        $this->expectOutputString("1\n");
        $this->expectException(\JsonException::class);
        $response->sendContent();
    }

    public function testPrettyPrintingIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        new StreamedNdjsonResponse([], 200, [], \JSON_PRETTY_PRINT);
    }
}
