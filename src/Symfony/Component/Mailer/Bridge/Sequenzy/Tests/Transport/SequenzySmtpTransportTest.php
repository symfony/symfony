<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sequenzy\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Sequenzy\Transport\SequenzySmtpTransport;

class SequenzySmtpTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(SequenzySmtpTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): iterable
    {
        yield [
            new SequenzySmtpTransport('API_KEY'),
            'smtp://smtp.sequenzy.com:587',
        ];

        yield [
            new SequenzySmtpTransport('API_KEY', null, null, true),
            'smtps://smtp.sequenzy.com',
        ];

        yield [
            new SequenzySmtpTransport('API_KEY', 'smtp.custom.example'),
            'smtp://smtp.custom.example:587',
        ];

        yield [
            new SequenzySmtpTransport('API_KEY', 'smtp.custom.example', null, true),
            'smtps://smtp.custom.example',
        ];

        yield 'a port of your own' => [
            new SequenzySmtpTransport('API_KEY', null, 2525),
            'smtp://smtp.sequenzy.com:2525',
        ];

        yield 'a port of your own, TLS from the start' => [
            new SequenzySmtpTransport('API_KEY', null, 2465, true),
            'smtps://smtp.sequenzy.com:2465',
        ];

        yield 'port 465 alone is TLS from the start' => [
            new SequenzySmtpTransport('API_KEY', null, 465),
            'smtps://smtp.sequenzy.com',
        ];
    }

    public function testCredentialsAndTlsRequirement()
    {
        $transport = new SequenzySmtpTransport('seq_live_test_key');

        $this->assertSame('api', $transport->getUsername());
        $this->assertSame('seq_live_test_key', $transport->getPassword());
        $this->assertTrue($transport->isTlsRequired());
    }
}
