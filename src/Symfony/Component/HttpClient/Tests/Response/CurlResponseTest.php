<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\Response;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Chunk\FirstChunk;
use Symfony\Component\HttpClient\Internal\CurlClientState;
use Symfony\Component\HttpClient\Response\CurlResponse;

#[RequiresPhpExtension('curl')]
class CurlResponseTest extends TestCase
{
    public function testInterleavedStreamsTrackTheirOwnResponses()
    {
        $multi = new CurlClientState(0, 0);
        $responses = [];

        for ($i = 0; $i < 4; ++$i) {
            $ch = curl_init('http://localhost/');
            $responses[$i] = new CurlResponse($multi, $ch, ['on_progress' => null, 'timeout' => 60]);
            curl_multi_remove_handle($multi->handle, $ch);
            curl_setopt($ch, \CURLOPT_PRIVATE, 'C0');
            $ids[$i] = (int) $ch;
        }

        try {
            $outer = CurlResponse::stream([$responses[0], $responses[1]]);
            $inner = CurlResponse::stream([$responses[2], $responses[3]]);
            $multi->handlesActivity[$ids[1]] = [new FirstChunk()];
            $multi->handlesActivity[$ids[2]] = [new FirstChunk()];

            $this->assertSame($responses[1], $outer->key());
            $this->assertSame([$ids[0], $ids[1]], array_keys($multi->streamingResponses));
            $this->assertSame($responses[2], $inner->key());
            $this->assertSame([$ids[2], $ids[3]], array_keys($multi->streamingResponses));

            $multi->handlesActivity[$ids[0]] = [new FirstChunk(), null, null];
            $outer->next();
            $this->assertSame($responses[0], $outer->key());
            $this->assertSame([$ids[0], $ids[1]], array_keys($multi->streamingResponses));
            $outer->next();
            $this->assertTrue($outer->current()->isLast());
            $this->assertSame([$ids[1]], array_keys($multi->streamingResponses));
        } finally {
            foreach ($responses as $response) {
                $response->cancel();
            }
        }
    }

    #[DataProvider('provideTimeoutsAboveWhatCurlAccepts')]
    public function testSelectCapsTheTimeoutCurlAccepts(float $timeout)
    {
        $select = new \ReflectionMethod(CurlResponse::class, 'select');

        // curl takes the timeout as milliseconds in a signed 32-bit int, so anything
        // above 2147483.647 seconds is rejected: a warning before PHP 8.5, a
        // ValueError since. Either way the request that reached select() is lost.
        $this->assertSame(0, $select->invoke(null, new CurlClientState(0, 0), $timeout));
    }

    public static function provideTimeoutsAboveWhatCurlAccepts(): iterable
    {
        yield 'just above the limit' => [2147483.648];
        yield 'the value suggested for the cap' => [2147484.0];
        yield 'a max_duration of a year' => [31536000.0 * 100];
        yield 'within the limit is untouched' => [2147483.647];
    }
}
