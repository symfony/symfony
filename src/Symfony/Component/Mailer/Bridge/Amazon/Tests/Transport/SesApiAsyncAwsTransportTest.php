<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Amazon\Tests\Transport;

use AsyncAws\Core\Configuration;
use AsyncAws\Core\Credentials\NullProvider;
use AsyncAws\Ses\SesClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Amazon\Transport\SesApiAsyncAwsTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SesApiAsyncAwsTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(SesApiAsyncAwsTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData()
    {
        return [
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY']))),
                'ses+api://ACCESS_KEY@us-east-1',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'region' => 'us-west-1']))),
                'ses+api://ACCESS_KEY@us-west-1',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'endpoint' => 'https://example.com']))),
                'ses+api://ACCESS_KEY@example.com',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'endpoint' => 'https://example.com:99']))),
                'ses+api://ACCESS_KEY@example.com:99',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'sessionToken' => 'SESSION_TOKEN']))),
                'ses+api://ACCESS_KEY@us-east-1',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'region' => 'us-west-1', 'sessionToken' => 'SESSION_TOKEN']))),
                'ses+api://ACCESS_KEY@us-west-1',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'endpoint' => 'https://example.com', 'sessionToken' => 'SESSION_TOKEN']))),
                'ses+api://ACCESS_KEY@example.com',
            ],
            [
                new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false, 'accessKeyId' => 'ACCESS_KEY', 'accessKeySecret' => 'SECRET_KEY', 'endpoint' => 'https://example.com:99', 'sessionToken' => 'SESSION_TOKEN']))),
                'ses+api://ACCESS_KEY@example.com:99',
            ],
        ];
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://email.us-east-1.amazonaws.com/v2/email/outbound-emails', $url);

            $content = json_decode($options['body'], true);

            $this->assertSame('Hello!', $content['Content']['Simple']['Subject']['Data']);
            $this->assertSame('"Saif Eddin" <saif.gmati@symfony.com>', $content['Destination']['ToAddresses'][0]);
            $this->assertSame('=?UTF-8?B?SsOpcsOpbXk=?= <jeremy@derusse.com>', $content['Destination']['CcAddresses'][0]);
            $this->assertSame('=?UTF-8?B?RmFiacOpbg==?= <fabpot@symfony.com>', $content['FromEmailAddress']);
            $this->assertSame('Hello There!', $content['Content']['Simple']['Body']['Text']['Data']);
            $this->assertSame('<b>Hello There!</b>', $content['Content']['Simple']['Body']['Html']['Data']);
            $this->assertSame(['replyto-1@example.com', 'replyto-2@example.com'], $content['ReplyToAddresses']);
            $this->assertSame('aws-configuration-set-name', $content['ConfigurationSetName']);
            $this->assertSame('aws-source-arn', $content['FromEmailAddressIdentityArn']);
            $this->assertSame('bounces@example.com', $content['FeedbackForwardingEmailAddress']);
            $this->assertSame([['Name' => 'tagName1', 'Value' => 'tag Value1'], ['Name' => 'tagName2', 'Value' => 'tag Value2']], $content['EmailTags']);
            $this->assertSame(['ContactListName' => 'TestContactList', 'TopicName' => 'TestNewsletter'], $content['ListManagementOptions']);
            $this->assertSame([['Name' => 'X-Custom-Header', 'Value' => 'foobar']], $content['Content']['Simple']['Headers']);

            $json = '{"MessageId": "foobar"}';

            return new MockResponse($json, [
                'http_code' => 200,
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->cc(new Address('jeremy@derusse.com', 'Jérémy'))
            ->from(new Address('fabpot@symfony.com', 'Fabién'))
            ->text('Hello There!')
            ->html('<b>Hello There!</b>')
            ->replyTo(new Address('replyto-1@example.com'), new Address('replyto-2@example.com'))
            ->returnPath(new Address('bounces@example.com'));

        $mail->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', 'aws-configuration-set-name');
        $mail->getHeaders()->addTextHeader('X-SES-SOURCE-ARN', 'aws-source-arn');
        $mail->getHeaders()->addTextHeader('X-SES-LIST-MANAGEMENT-OPTIONS', 'contactListName=TestContactList;topicName=TestNewsletter');
        $mail->getHeaders()->addTextHeader('X-Custom-Header', 'foobar');
        $mail->getHeaders()->add(new MetadataHeader('tagName1', 'tag Value1'));
        $mail->getHeaders()->add(new MetadataHeader('tagName2', 'tag Value2'));

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendWithTenant()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame('my-tenant', $content['TenantName']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = (new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client)))->setTenant('my-tenant');

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $transport->send($mail);
    }

    public function testSendWithoutTenant()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertArrayNotHasKey('TenantName', $content);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $transport->send($mail);
    }

    public function testSendWithTenantHeaderOverridesConfiguredTenant()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame('header-tenant', $content['TenantName']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = (new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client)))->setTenant('dsn-tenant');

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');
        $mail->getHeaders()->addTextHeader('X-SES-TENANT', 'header-tenant');

        $transport->send($mail);
    }

    public function testSendWithTenantHeaderDoesNotLeakAsCustomHeader()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame('header-tenant', $content['TenantName']);
            $this->assertArrayNotHasKey('Headers', $content['Content']['Simple']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');
        $mail->getHeaders()->addTextHeader('X-SES-TENANT', 'header-tenant');

        $transport->send($mail);
    }

    public function testSendWithNonAsciiCustomHeaders()
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $headers = [];
            foreach ($content['Content']['Simple']['Headers'] as $header) {
                $headers[$header['Name']] = $header['Value'];
            }

            // ASCII header should be sent as-is
            self::assertSame('foobar', $headers['X-Ascii-Header']);

            // Non-ASCII header should be base64-encoded per RFC 2047
            self::assertSame('=?UTF-8?B?'.base64_encode('éééééééé').'?=', $headers['X-NonAscii-Header']);

            // Ensure the encoded value only contains printable ASCII characters (char codes 32-126)
            self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $headers['X-NonAscii-Header']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $mail->getHeaders()->addTextHeader('X-Ascii-Header', 'foobar');
        $mail->getHeaders()->addTextHeader('X-NonAscii-Header', 'éééééééé');

        $transport->send($mail);
    }

    public function testSendWithAttachment()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);
            $raw = base64_decode($content['Content']['Raw']['Data']);

            $this->assertStringContainsString('Content-Disposition: attachment; name=foo.txt', $raw);
            $this->assertStringNotContainsString('X-Metadata-tagName1', $raw);
            $this->assertStringNotContainsString('X-Metadata-tagName2', $raw);
            $this->assertSame([['Name' => 'tagName1', 'Value' => 'tag Value1'], ['Name' => 'tagName2', 'Value' => 'tag Value2']], $content['EmailTags']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!')
            ->attach('some attachment', 'foo.txt');

        $mail->getHeaders()->add(new MetadataHeader('tagName1', 'tag Value1'));
        $mail->getHeaders()->add(new MetadataHeader('tagName2', 'tag Value2'));

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendRemoteTemplate()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://email.us-east-1.amazonaws.com/v2/email/outbound-emails', $url);

            $content = json_decode($options['body'], true);

            $this->assertSame('welcome', $content['Content']['Template']['TemplateName']);
            $this->assertSame('{"firstName":"Fabien"}', $content['Content']['Template']['TemplateData']);
            $this->assertSame([['Name' => 'X-Custom-Header', 'Value' => 'foobar']], $content['Content']['Template']['Headers']);
            $this->assertArrayNotHasKey('Simple', $content['Content']);

            $json = '{"MessageId": "foobar"}';

            return new MockResponse($json, [
                'http_code' => 200,
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = (new RemoteTemplateEmail())
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->template('welcome', ['firstName' => 'Fabien']);
        $mail->getHeaders()->addTextHeader('X-Custom-Header', 'foobar');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testRemoteTemplateRejectsSubject()
    {
        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), new MockHttpClient()));

        $mail = (new RemoteTemplateEmail())
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->subject('Hello!')
            ->template('welcome');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Amazon SES does not support overriding the subject of a template; define the subject in the template itself.');

        $transport->send($mail);
    }

    public function testRemoteTemplateRejectsAttachments()
    {
        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), new MockHttpClient()));

        $mail = (new RemoteTemplateEmail())
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->template('welcome')
            ->attach('some attachment', 'attachment.txt');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Amazon SES API does not support attachments when using a remote template.');

        $transport->send($mail);
    }

    public function testSendHidesTheRecipientsThatAreOnlyInTheEnvelope()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame(['alice@example.com'], $content['Destination']['ToAddresses']);
            $this->assertSame(['archive@example.com'], $content['Destination']['BccAddresses']);

            return new MockResponse('{"MessageId": "foobar"}', [
                'http_code' => 200,
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to('alice@example.com')
            ->from('newsletter@example.com')
            ->text('Hello There!');

        $message = $transport->send($mail, new Envelope(new Address('bounces@example.com'), [new Address('alice@example.com'), new Address('archive@example.com')]));

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendWithEnvelopeKeepsCcAndBccOutOfToAddresses()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame(['bob@example.com', 'alice@example.com'], $content['Destination']['ToAddresses']);
            $this->assertSame(['carol@example.com'], $content['Destination']['CcAddresses']);
            $this->assertSame(['dave@example.com', 'bob@example.com'], $content['Destination']['BccAddresses']);

            return new MockResponse('{"MessageId": "foobar"}', [
                'http_code' => 200,
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to('alice@example.com', 'bob@example.com')
            ->cc('carol@example.com')
            ->bcc('dave@example.com', 'bob@example.com')
            ->from('newsletter@example.com')
            ->text('Hello There!');

        $message = $transport->send($mail, new Envelope(new Address('bounces@example.com'), [new Address('dave@example.com'), new Address('carol@example.com'), new Address('bob@example.com'), new Address('alice@example.com')]));

        $this->assertSame('foobar', $message->getMessageId());
    }

    #[DataProvider('provideCcAndBccSentToApi')]
    public function testCcAndBccNotInTheEnvelopeAreNotSent(array $expectedDestination, array $envelopeRecipients)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedDestination): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame($expectedDestination, $content['Destination']);

            return new MockResponse('{"MessageId": "foobar"}', [
                'http_code' => 200,
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to('alice@example.com')
            ->cc('carol@example.com', 'erin@example.com')
            ->bcc('dave@example.com')
            ->from('newsletter@example.com')
            ->text('Hello There!');

        $transport->send($mail, new Envelope(new Address('bounces@example.com'), \array_map(static fn (string $address) => new Address($address), $envelopeRecipients)));

        $this->assertSame(1, $client->getRequestsCount());
    }

    public static function provideCcAndBccSentToApi(): iterable
    {
        yield 'envelope redirected to another recipient' => [
            ['ToAddresses' => ['dev@example.com']],
            ['dev@example.com'],
        ];
        yield 'envelope with all the recipients' => [
            ['ToAddresses' => ['alice@example.com'], 'CcAddresses' => ['carol@example.com', 'erin@example.com'], 'BccAddresses' => ['dave@example.com']],
            ['alice@example.com', 'carol@example.com', 'erin@example.com', 'dave@example.com'],
        ];
        yield 'envelope with some of the recipients' => [
            ['ToAddresses' => ['alice@example.com'], 'CcAddresses' => ['erin@example.com']],
            ['alice@example.com', 'erin@example.com'],
        ];
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options): ResponseInterface {
            $json = json_encode([
                'message' => 'i\'m a teapot',
                'type' => 'sender',
            ]);

            return new MockResponse($json, [
                'http_code' => 418,
                'response_headers' => [
                    'x-amzn-errortype' => '418',
                ],
            ]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create([]), new NullProvider(), $client));

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: i\'m a teapot (code 418).');
        $transport->send($mail);
    }

    public function testSendWithBodiesFromResources()
    {
        $bodies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): ResponseInterface {
            $bodies[] = json_decode($options['body'], true)['Content']['Simple']['Body'];

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $text = fopen('php://memory', 'r+');
        fwrite($text, 'Hello There!');
        $html = fopen('php://memory', 'r+');
        fwrite($html, '<b>Hello There!</b>');

        $mail = (new Email())
            ->subject('Hello!')
            ->to('saif.gmati@symfony.com')
            ->from('fabpot@symfony.com')
            ->text($text)
            ->html($html, 'iso-8859-1');

        $transport->send($mail);
        $transport->send($mail);

        $expected = [
            'Text' => ['Data' => 'Hello There!', 'Charset' => 'utf-8'],
            'Html' => ['Data' => '<b>Hello There!</b>', 'Charset' => 'iso-8859-1'],
        ];
        $this->assertSame([$expected, $expected], $bodies);
    }

    public function testBodyFromNonSeekableResourceIsNotSentEmpty()
    {
        $client = new MockHttpClient(static fn () => new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]));
        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $mail = (new Email())
            ->to('saif.gmati@symfony.com')
            ->from('fabpot@symfony.com')
            ->subject('Hello!')
            ->text(popen('echo content', 'r'));

        $transport->send($mail);

        $this->expectExceptionMessage('The body of the email comes from a resource that cannot be read again.');

        $transport->send($mail);
    }

    public function testSendRawMessage()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $content = json_decode($options['body'], true);

            $this->assertSame("Subject: Hello!\r\n\r\nHello There!", base64_decode($content['Content']['Raw']['Data']));
            $this->assertSame(['saif.gmati@symfony.com'], $content['Destination']['ToAddresses']);

            return new MockResponse('{"MessageId": "foobar"}', ['http_code' => 200]);
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));

        $envelope = new Envelope(new Address('fabpot@symfony.com'), [new Address('saif.gmati@symfony.com')]);
        $message = $transport->send(new RawMessage("Subject: Hello!\r\n\r\nHello There!"), $envelope);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testBodiesEqualToZero()
    {
        $body = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): ResponseInterface {
            $body = json_decode($options['body'], true)['Content']['Simple']['Body'];

            return new MockResponse('{"MessageId": "foobar"}');
        });

        $transport = new SesApiAsyncAwsTransport(new SesClient(Configuration::create(['sharedConfigFile' => false]), new NullProvider(), $client));
        $transport->send((new Email())->from('foo@example.com')->to('bar@example.com')->subject('Hello!')->text('0')->html('0'));

        $this->assertSame('0', $body['Text']['Data'] ?? null);
        $this->assertSame('0', $body['Html']['Data'] ?? null);
    }
}
