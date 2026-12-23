<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Transport\Smtp\Stream;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

class SocketStreamTest extends TestCase
{
    public function testSocketErrorNoConnection()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/Connection refused|unable to connect/i');
        $s = new SocketStream();
        $s->setTimeout(0.1);
        $s->setPort(9999);
        $s->initialize();
    }

    #[Group('network')]
    public function testSocketErrorBeforeConnectError()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/no valid certs found cafile stream|Unable to find the socket transport "ssl"/');
        $s = new SocketStream();
        $s->setStreamOptions([
            'ssl' => [
                // not a CA file :)
                'cafile' => __FILE__,
            ],
        ]);
        $s->setHost('smtp.gmail.com');
        $s->setPort(465);
        $s->initialize();
    }

    #[RequiresPhpExtension('openssl')]
    public function testOverlappingHandshakesReportTheirOwnErrors()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $stream = $this->createSuspendingStream($listener);
        $plain = (clone $stream)->disableTls();
        $plain->initialize();
        $connect = new \Fiber($stream->initialize(...));
        $startTls = new \Fiber($plain->startTLS(...));

        $errors = $warnings = [];
        set_error_handler(static function ($type, $message, $file) use (&$warnings) { $warnings[] = $file; });
        try {
            $connect->start();
            $startTls->start();
            foreach ([$connect, $startTls] as $fiber) {
                try {
                    $fiber->resume();
                } catch (TransportException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame([__FILE__, __FILE__], $warnings);
        $this->assertStringStartsWith(\sprintf('Connection could not be established with host "ssl://127.0.0.1:%s": ', $stream->getPort()), $errors[0]);
        $this->assertStringContainsString('no valid certs found', $errors[0]);
        $this->assertStringStartsWith('Unable to connect with STARTTLS: ', $errors[1]);
        $this->assertStringContainsString('no valid certs found', $errors[1]);
    }

    #[RequiresPhpExtension('openssl')]
    public function testConnectionFailureWhenAnotherHandlerSilencesTheWarning()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $stream = $this->createSuspendingStream($listener);
        $connect = new \Fiber($stream->initialize(...));
        $connect->start();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage(\sprintf('Connection could not be established with host "ssl://127.0.0.1:%s".', $stream->getPort()));
        set_error_handler(static fn () => true);
        try {
            $connect->resume();
        } finally {
            restore_error_handler();
        }
    }

    private function createSuspendingStream($listener): SocketStream
    {
        [, $port] = explode(':', stream_socket_get_name($listener, false));
        $stream = (new SocketStream())->setHost('127.0.0.1')->setPort($port)->setTimeout(1);

        return $stream->setStreamOptions(['ssl' => ['cafile' => new class implements \Stringable {
            public function __toString(): string
            {
                \Fiber::suspend();
                fopen(__FILE__.'.missing', 'r');

                return __FILE__; // not a CA file
            }
        }]]);
    }
}
