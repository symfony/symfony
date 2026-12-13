<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GoSms\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Notifier\Bridge\GoSms\GoSmsTransportFactory;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;

final class GoSmsTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): GoSmsTransportFactory
    {
        return new GoSmsTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield ['gosms://app.gosms.eu?channel=123', 'gosms://clientId:clientSecret@default?channel=123'];
        yield ['gosms://host.test?channel=123', 'gosms://clientId:clientSecret@host.test?channel=123'];
        yield ['gosms://host.test:8080?channel=123', 'gosms://clientId:clientSecret@host.test:8080?channel=123&ssl=false'];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'gosms://clientId:clientSecret@default?channel=123'];
        yield [false, 'somethingElse://clientId:clientSecret@default?channel=123'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield 'missing client ID' => ['gosms://default?channel=123'];
        yield 'missing client secret' => ['gosms://clientId@default?channel=123'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield 'missing channel' => ['gosms://clientId:clientSecret@default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://clientId:clientSecret@default?channel=123'];
    }

    #[DataProvider('invalidChannelProvider')]
    public function testInvalidChannel(string $channel)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "channel" option must be the numeric ID of a GoSMS channel.');

        $this->createFactory()->create(new Dsn('gosms://clientId:clientSecret@default?channel='.$channel));
    }

    public static function invalidChannelProvider(): iterable
    {
        yield 'name' => ['sms'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.5'];
    }

    public function testCreateWithCache()
    {
        $cache = new ArrayAdapter();
        $client = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'token', 'expires_in' => 3600]),
            new JsonMockResponse(['recipients' => ['invalid' => []], 'link' => 'api/v1/messages/42'], ['http_code' => 201]),
        ]);

        (new GoSmsTransportFactory(null, $client, $cache))->create(new Dsn('gosms://clientId:clientSecret@default?channel=123'))->send(new SmsMessage('+420111222333', 'Hello!'));

        $this->assertCount(1, $cache->getValues());
    }
}
