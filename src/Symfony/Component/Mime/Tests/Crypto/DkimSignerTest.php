<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Crypto;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\AbstractPart;

#[RequiresPhpExtension('openssl')]
class DkimSignerTest extends TestCase
{
    use ClockSensitiveTrait;

    private static string $pk = <<<EOF
        -----BEGIN RSA PRIVATE KEY-----
        MIICXAIBAAKBgQC6lQYNOMaboSOE/c2KNl8Rwk61zoMXrEmXC926an3/jHrtj9wB
        ndP2DY2nUyz0vpmJlcDOjDwTGs8U/C7zn7PDdZ8EuuxlAa7oNo/38YYV+5Oki93m
        io6rGV8zLMGLLygAB1sJaJVP5W9wm0RLY776YFL4V/nekA5ZTnA4+KaIYwIDAQAB
        AoGAJLhjgoKkA8kI1omkxAjDWRlmqD1Ga4hKy2FYd/GxbnPVVZ+0atUG/Cvarw2d
        kWVZjkxcr8nFoPTrwHOJQgUyOXWLuIuirznoTtDKzC+4JlDsZJd8hkVohqwKfdPA
        v4iYceN6V0YRQpsLVwKJinr5k6oHpCGs3sNffpHQzrXc24ECQQDb0JLiMm5OZoYZ
        G3739DsYVycUmYmYJtXuUBHTIwBAaOyo0yEmeQ8Li4H5dSSWqeOO0XrfP7cQ3TOm
        6LuSrIXDAkEA2Uv2PuteQXGSzOEuQbDbYeR0Le0drDUFJkXBM4oS3XB3wx2+umD+
        WqpfLEIXWV3/hkuottTmlsQuuAP3Xv+o4QJAf5FyTRfbcGCLnnKYoyn4Sc36fjgE
        5GpVaXLKhXAgq0C5Z9jvujYzhw21pqJXU6DQ0Ye8+WcuxPi7Czix8xNwpQJBAMm1
        vexCSMivSPpuvaW1KrEAhOhtB/JndVRFxEa3kTOFx2aUIgyZJQO8y4QmBc6rdxuO
        +BpgH30st8GRzPuej4ECQAsLon/QgsyhkfquBMLDC1uhO027K59C/aYRlufPyHkq
        HIyrMg2pQ46h2ybEuB50Cs+xF19KwBuGafBtRjkvXdU=
        -----END RSA PRIVATE KEY-----
        EOF;

    #[DataProvider('getSignData')]
    public function testSign(int $time, string $bodyCanon, string $headerCanon, string $header)
    {
        self::mockTime(\DateTimeImmutable::createFromTimestamp($time));

        $message = (new Email())
            ->from(new Address('fabien@testdkim.symfony.net', 'Fabién'))
            ->to('fabien.potencier@gmail.com')
            ->subject('Tést')
            ->text("Some body \n \n This \r\n\r\n is really interesting and at the same time very long line to see if everything works as expected, does it?\r\n\r\n\r\n\r\n")
            ->date(new \DateTimeImmutable('2005-10-15', new \DateTimeZone('Europe/Paris')));

        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');
        $signedMessage = $signer->sign($message, [
            'header_canon' => $headerCanon,
            'body_canon' => $bodyCanon,
            'headers_to_ignore' => ['Message-ID'],
        ]);

        $this->assertSame($message->getBody()->toString(), $signedMessage->getBody()->toString());
        $this->assertTrue($signedMessage->getHeaders()->has('DKIM-Signature'));
        $this->assertEquals($header, $signedMessage->getHeaders()->get('DKIM-Signature')->getBody());
    }

    public static function getSignData()
    {
        yield 'simple/simple' => [
            1591597074, DkimSigner::CANON_SIMPLE, DkimSigner::CANON_SIMPLE,
            'v=1; q=dns/txt; a=rsa-sha256; bh=JC6qmm3afMaxL3Rm1YHxrzIpqiUuB7aAarWMcZfuca4=; d=testdkim.symfony.net; h=From: To: Subject: Date: MIME-Version: Content-Type: Content-Transfer-Encoding: Content-Type: Content-Transfer-Encoding: From: Subject: To: Cc: Reply-To; i=@testdkim.symfony.net; s=sf; t=1591597074; c=simple/simple; b=RMZZfoGcDOcLbOx9MQdykQBEoOGAnapXF/UMdM/bRjYyf9/e7nWXsAbTE+6h5j6gwCtT6gz4v sD/v6OVm4Xbwlm2DWXRiSWTbDqyMkGEBCbU8S8/BpqNlrZd9ZLJAxnnfFQCCvNPy1H/z4JIxk sDmIae7Kex/DCR9lJctt0evvg=',
        ];

        yield 'relaxed/simple' => [
            1591597424, DkimSigner::CANON_RELAXED, DkimSigner::CANON_SIMPLE,
            'v=1; q=dns/txt; a=rsa-sha256; bh=JC6qmm3afMaxL3Rm1YHxrzIpqiUuB7aAarWMcZfuca4=; d=testdkim.symfony.net; h=From: To: Subject: Date: MIME-Version: Content-Type: Content-Transfer-Encoding: Content-Type: Content-Transfer-Encoding: From: Subject: To: Cc: Reply-To; i=@testdkim.symfony.net; s=sf; t=1591597424; c=simple/relaxed; b=Bf2WEBctEfGl+ZOXs9dHzpoCcQowdbWHZTg8dhsZyuKtwJdsfBVLKXzSGaivPyYNDD37vH3fd JnmCyhteJvlHm4VwJ95+CFRQYoeTSMQ4tfO2uiwIY6ZX43sJq9qQRga9LMEyVD9hdQ1ArZDBF AUteqr/tYOz+iJgUVXBXkh1zo=',
        ];

        yield 'relaxed/relaxed' => [
            1591597493, DkimSigner::CANON_RELAXED, DkimSigner::CANON_RELAXED,
            'v=1; q=dns/txt; a=rsa-sha256; bh=JC6qmm3afMaxL3Rm1YHxrzIpqiUuB7aAarWMcZfuca4=; d=testdkim.symfony.net; h=From: To: Subject: Date: MIME-Version: Content-Type: Content-Transfer-Encoding: Content-Type: Content-Transfer-Encoding: From: Subject: To: Cc: Reply-To; i=@testdkim.symfony.net; s=sf; t=1591597493; c=relaxed/relaxed; b=MAHfBv8KjsPI163pop92CklpLcWngP6IErJCI2m+jRhmTyDn33zfSGRFYcbjeKQ/BwEcy7tfh lY8KeI5It1XME+fQB/R58jGNVxtEWM+6WgoBnro1WaXy5Jan4/ABPQUnn2NjnihzY1AjL2OQY 3G5n0Nd6g/zGVQOP48gDUjAhQ=',
        ];

        yield 'simple/relaxed' => [
            1591597612, DkimSigner::CANON_SIMPLE, DkimSigner::CANON_RELAXED,
            'v=1; q=dns/txt; a=rsa-sha256; bh=JC6qmm3afMaxL3Rm1YHxrzIpqiUuB7aAarWMcZfuca4=; d=testdkim.symfony.net; h=From: To: Subject: Date: MIME-Version: Content-Type: Content-Transfer-Encoding: Content-Type: Content-Transfer-Encoding: From: Subject: To: Cc: Reply-To; i=@testdkim.symfony.net; s=sf; t=1591597612; c=relaxed/simple; b=Y5F0AN/Aoo4sCGm0kbdtw9DP1VzfiYIu8cPv0f+u0zB3EFQXjFiTLpOhzukAETzJvFjzR3mLv m+9/oFkgX69eQdxBRcT+al/2r7rWGegoH9vIkXEu5HNYGYg6/hL0utdRYlp1UgrsQgf9FODq8 Cje4qo4Qz5p1Ardm6vTLLK4MA=',
        ];
    }

    public function testSignatureExpirationFollowsTheClock()
    {
        self::mockTime(\DateTimeImmutable::createFromTimestamp(1591597074));

        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body');

        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf', ['signature_expiration_delay' => 3600]);
        $signedMessage = $signer->sign($message);

        $this->assertStringContainsString(' t=1591597074; c=relaxed/relaxed; x=1591600674; b=', $signedMessage->getHeaders()->get('DKIM-Signature')->getBody());
    }

    #[RunInSeparateProcess]
    public function testSignatureTimeFollowsClockMockWithoutTheClockComponent()
    {
        ClassExistsMock::register(DkimSigner::class);
        ClassExistsMock::withMockedClasses([Clock::class => false]);
        ClockMock::register(DkimSigner::class);
        ClockMock::withClockMock(1591597074);

        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body');

        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf', ['signature_expiration_delay' => 3600]);
        $signedMessage = $signer->sign($message);

        $this->assertStringContainsString(' t=1591597074; c=relaxed/relaxed; x=1591600674; b=', $signedMessage->getHeaders()->get('DKIM-Signature')->getBody());
    }

    #[DataProvider('getForgedContentHeaders')]
    public function testSignHeadersOfTheBody(\Closure $forge)
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->subject('New comment')
            ->text("Someone wrote:\r\n\r\n--x\r\nContent-Type: text/html\r\n\r\n<h1>Hello</h1>\r\n--x--\r\n");
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $email = $signer->sign($message)->toString();
        $forgedEmail = $forge($email);

        $this->assertNotSame($email, $forgedEmail);
        $this->assertTrue(self::isSignatureValid($email));
        $this->assertFalse(self::isSignatureValid($forgedEmail));
    }

    public static function getForgedContentHeaders()
    {
        yield 'Content-Type replaced' => [static fn (string $email): string => str_replace("Content-Type: text/plain; charset=utf-8\r\n", "Content-Type: multipart/mixed; boundary=x\r\n", $email)];

        yield 'Content-Transfer-Encoding removed' => [static fn (string $email): string => str_replace("Content-Transfer-Encoding: quoted-printable\r\n", '', $email)];

        yield 'Content-Type prepended' => [static fn (string $email): string => "Content-Type: multipart/mixed; boundary=x\r\n".$email];

        yield 'Content-Transfer-Encoding prepended' => [static fn (string $email): string => "Content-Transfer-Encoding: base64\r\n".$email];
    }

    #[DataProvider('getAddedHeaders')]
    public function testSignHeadersOneMoreTimeThanTheyOccur(string $addedHeaders)
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->replyTo('support@testdkim.symfony.net')
            ->subject('New comment')
            ->text('Some body');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $email = $signer->sign($message)->toString();

        $this->assertTrue(self::isSignatureValid($email));
        $this->assertFalse(self::isSignatureValid($addedHeaders.$email));
    }

    public static function getAddedHeaders()
    {
        yield 'From' => ["From: attacker@example.com\r\n"];
        yield 'Subject' => ["Subject: Urgent\r\n"];
        yield 'To' => ["To: victim@example.com\r\n"];
        yield 'Cc' => ["Cc: victim@example.com\r\n"];
        yield 'Reply-To' => ["Reply-To: attacker@example.com\r\n"];
    }

    public function testSignHeaderWithASingleTab()
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->subject("New\tcomment")
            ->text('Some body');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $this->assertTrue(self::isSignatureValid($signer->sign($message)->toString()));
    }

    public function testSignHeadersOfAMultipartBody()
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body')
            ->html('<p>Some body</p>');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $email = $signer->sign($message)->toString();

        $this->assertTrue(self::isSignatureValid($email));
        $this->assertFalse(self::isSignatureValid(str_replace('Content-Type: multipart/alternative;', 'Content-Type: multipart/mixed;', $email)));
        $this->assertFalse(self::isSignatureValid("Content-Transfer-Encoding: base64\r\n".$email));
    }

    public function testSignAttachmentFromNonSeekableResource()
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body')
            ->attach(popen('echo content', 'r'), 'content.txt');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $email = $signer->sign($message)->toString();

        $this->assertTrue(self::isSignatureValid($email));
        $this->assertStringContainsString('Y29udGVud', $email);
    }

    public function testIgnoreHeadersOfTheBody()
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $signedMessage = $signer->sign($message, ['headers_to_ignore' => ['Content-Type', 'Content-Transfer-Encoding']]);

        $this->assertStringContainsString(' h=From: To: MIME-Version: Date: Message-ID: From: Subject: To: Cc: Reply-To;', $signedMessage->getHeaders()->get('DKIM-Signature')->getBody());
    }

    public function testIgnoreTheHeaderThatTransportsReplace()
    {
        $message = (new Email())
            ->from('fabien@testdkim.symfony.net')
            ->to('fabien.potencier@gmail.com')
            ->text('Some body');
        $message->getHeaders()->addTextHeader('X-Track', 'opens=false; clicks=false');
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');

        $signedMessage = $signer->sign($message);
        $signedMessage->getHeaders()->remove('X-Track');

        $this->assertTrue(self::isSignatureValid($signedMessage->toString()));
    }

    public function testSignWithUnsupportedAlgorithm()
    {
        $message = $this->createStub(Message::class);

        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf', [
            'algorithm' => 'unsupported-value',
        ]);

        $this->expectExceptionObject(
            new \LogicException('Invalid DKIM signing algorithm "unsupported-value".')
        );

        $signer->sign($message, []);
    }

    #[DataProvider('getCanonicalizeHeaderData')]
    public function testCanonicalizeHeader(string $bodyCanon, string $canonBody, string $body, int $maxLength)
    {
        $message = (new Email())
            ->from(new Address('fabien@testdkim.symfony.net', 'Fabién'))
            ->to('fabien.potencier@gmail.com')
            ->subject('Tést')
            ->text($body)
        ;

        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');
        $signedMessage = $signer->sign($message, [
            'body_canon' => $bodyCanon,
            'body_max_length' => $maxLength,
            'body_show_length' => true,
        ]);

        preg_match('{bh=([^;]+).+l=([^;]+)}', $signedMessage->getHeaders()->get('DKIM-Signature')->getBody(), $matches);
        $bh = $matches[1];
        $l = $matches[2];
        $this->assertEquals(base64_encode(hash('sha256', $canonBody, true)), $bh);
        $this->assertEquals(\strlen($canonBody), $l);
    }

    public static function getCanonicalizeHeaderData()
    {
        yield 'simple_empty' => [
            DkimSigner::CANON_SIMPLE, "\r\n", '', \PHP_INT_MAX,
        ];
        yield 'relaxed_empty' => [
            DkimSigner::CANON_RELAXED, '', '', \PHP_INT_MAX,
        ];

        yield 'simple_empty_single_ending_CLRF' => [
            DkimSigner::CANON_SIMPLE, "\r\n", "\r\n", \PHP_INT_MAX,
        ];
        yield 'relaxed_empty_single_ending_CLRF' => [
            DkimSigner::CANON_RELAXED, '', "\r\n", \PHP_INT_MAX,
        ];

        yield 'simple_multiple_ending_CLRF' => [
            DkimSigner::CANON_SIMPLE, "Some body\r\n", "Some body\r\n\r\n\r\n\r\n\r\n\r\n", \PHP_INT_MAX,
        ];
        yield 'relaxed_multiple_ending_CLRF' => [
            DkimSigner::CANON_RELAXED, "Some body\r\n", "Some body\r\n\r\n\r\n\r\n\r\n\r\n", \PHP_INT_MAX,
        ];

        yield 'simple_basic' => [
            DkimSigner::CANON_SIMPLE, "Some body\r\n", "Some body\r\n", \PHP_INT_MAX,
        ];
        yield 'relaxed_basic' => [
            DkimSigner::CANON_RELAXED, "Some body\r\n", "Some body\r\n", \PHP_INT_MAX,
        ];

        $body = "Some    body      with whitespaces\r\n";
        yield 'simple_with_many_inline_whitespaces' => [
            DkimSigner::CANON_SIMPLE, $body, $body, \PHP_INT_MAX,
        ];
        yield 'relaxed_with_many_inline_whitespaces' => [
            DkimSigner::CANON_RELAXED, "Some body with whitespaces\r\n", $body, \PHP_INT_MAX,
        ];

        yield 'simple_basic_with_length' => [
            DkimSigner::CANON_SIMPLE, 'Some b', "Some body\r\n", 6,
        ];
        yield 'relaxed_basic_with_length' => [
            DkimSigner::CANON_RELAXED, 'Some b', "Some body\r\n", 6,
        ];

        yield 'simple_without_ending_CLRF_with_length' => [
            DkimSigner::CANON_SIMPLE, 'Some b', 'Some body', 6,
        ];
        yield 'relaxed_without_ending_CLRF_with_length' => [
            DkimSigner::CANON_RELAXED, 'Some b', 'Some body', 6,
        ];

        yield 'simple_length_in_the_ending_CLRF' => [
            DkimSigner::CANON_SIMPLE, "Some body\r", 'Some body', 10,
        ];
        yield 'relaxed_length_in_the_ending_CLRF' => [
            DkimSigner::CANON_RELAXED, "Some body\r", 'Some body', 10,
        ];
    }

    #[DataProvider('getCanonicalizeBodyChunksData')]
    public function testCanonicalizeBodyChunks(string $bodyCanon, string $canonBody, array $chunks)
    {
        $body = $this->createStub(AbstractPart::class);
        $body->method('getPreparedHeaders')->willReturn(new Headers());
        $body->method('bodyToIterable')->willReturn($chunks);

        $headers = (new Headers())->addMailboxListHeader('From', ['fabien@testdkim.symfony.net']);
        $signer = new DkimSigner(self::$pk, 'testdkim.symfony.net', 'sf');
        $signedMessage = $signer->sign(new Message($headers, $body), ['body_canon' => $bodyCanon, 'body_show_length' => true]);

        $signature = $signedMessage->getHeaders()->get('DKIM-Signature')->getBody();
        $this->assertStringContainsString(' bh='.base64_encode(hash('sha256', $canonBody, true)).';', $signature);
        $this->assertStringContainsString(' l='.\strlen($canonBody).';', $signature);
    }

    public static function getCanonicalizeBodyChunksData()
    {
        $chunks = ['Some ', "big \t", " body \r\n", " \r", "\n", "\r\n", "end\t", "\r\n", "\r\n "];
        yield 'simple_blanks_between_chunks' => [
            DkimSigner::CANON_SIMPLE, "Some big \t body \r\n \r\n\r\nend\t\r\n\r\n \r\n", $chunks,
        ];
        yield 'relaxed_blanks_between_chunks' => [
            DkimSigner::CANON_RELAXED, "Some big body\r\n\r\n\r\nend\r\n", $chunks,
        ];

        yield 'simple_blank_chunks' => [
            DkimSigner::CANON_SIMPLE, "\r\n", ["\r\n", "\r\n"],
        ];
        yield 'relaxed_blank_chunks' => [
            DkimSigner::CANON_RELAXED, '', [' ', "\r\n", "\t"],
        ];

        foreach ([65533, 65534, 65535, 65536] as $length) {
            $line = str_repeat('a', $length);
            yield 'simple_long_line_'.$length => [
                DkimSigner::CANON_SIMPLE, $line." \r\n\r\nend\r\n", [$line." \r\n\r\nend\r\n\r\n"],
            ];
            yield 'relaxed_long_line_'.$length => [
                DkimSigner::CANON_RELAXED, $line."\r\n\r\nend\r\n", [$line." \r\n\r\nend\r\n\r\n"],
            ];
        }
    }

    /**
     * Verifies a relaxed/relaxed signature like a receiver does (RFC 6376, section 6.1).
     */
    private static function isSignatureValid(string $email): bool
    {
        [$head, $body] = explode("\r\n\r\n", $email, 2);
        $fields = preg_split('/\r\n(?![ \t])/', $head);
        $canonicalize = static function (string $field): string {
            [$name, $value] = explode(':', $field, 2);

            return strtolower(trim($name)).':'.trim(preg_replace('/[ \t]+/', ' ', str_replace("\r\n", '', $value)));
        };

        foreach ($fields as $i => $field) {
            if (0 === stripos($field, 'DKIM-Signature:')) {
                $signature = $canonicalize($field);
                unset($fields[$i]);
                break;
            }
        }
        preg_match('/ bh=([^;]+);.* h=([^;]+);.* b=(.+)$/', $signature, $tags);

        $lines = \array_map(static fn (string $line): string => rtrim(preg_replace('/[ \t]+/', ' ', $line), ' '), explode("\r\n", $body));
        $body = rtrim(implode("\r\n", $lines), "\r\n");
        if (base64_encode(hash('sha256', '' === $body ? '' : $body."\r\n", true)) !== $tags[1]) {
            return false;
        }

        $data = '';
        foreach (explode(':', $tags[2]) as $name) {
            // each name takes the last field that is not taken yet (RFC 6376, section 5.4.2)
            foreach (array_reverse($fields, true) as $i => $field) {
                if (0 === strcasecmp(trim($name), strstr($field, ':', true))) {
                    $data .= $canonicalize($field)."\r\n";
                    unset($fields[$i]);
                    break;
                }
            }
        }
        $data .= substr($signature, 0, -\strlen($tags[3]));
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private(self::$pk))['key'];

        return 1 === openssl_verify($data, base64_decode(str_replace(' ', '', $tags[3])), $publicKey, \OPENSSL_ALGO_SHA256);
    }
}
