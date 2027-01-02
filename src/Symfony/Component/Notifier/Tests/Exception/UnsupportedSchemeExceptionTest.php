<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Exception;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\Notifier\Bridge;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport;
use Symfony\Component\Notifier\Transport\Dsn;

#[RunTestsInSeparateProcesses]
final class UnsupportedSchemeExceptionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ClassExistsMock::register(__CLASS__);
        ClassExistsMock::withMockedClasses([
            Bridge\AllMySms\AllMySmsTransportFactory::class => false,
            Bridge\AmazonSns\AmazonSnsTransportFactory::class => false,
            Bridge\Bandwidth\BandwidthTransportFactory::class => false,
            Bridge\Bluesky\BlueskyTransportFactory::class => false,
            Bridge\Brevo\BrevoTransportFactory::class => false,
            Bridge\Chatwork\ChatworkTransportFactory::class => false,
            Bridge\ClickSend\ClickSendTransportFactory::class => false,
            Bridge\Clickatell\ClickatellTransportFactory::class => false,
            Bridge\ContactEveryone\ContactEveryoneTransportFactory::class => false,
            Bridge\Discord\DiscordTransportFactory::class => false,
            Bridge\Engagespot\EngagespotTransportFactory::class => false,
            Bridge\Esendex\EsendexTransportFactory::class => false,
            Bridge\Expo\ExpoTransportFactory::class => false,
            Bridge\FacebookPage\FacebookPageTransportFactory::class => false,
            Bridge\FakeChat\FakeChatTransportFactory::class => false,
            Bridge\FakeSms\FakeSmsTransportFactory::class => false,
            Bridge\FarazSms\FarazSmsTransportFactory::class => false,
            Bridge\Firebase\FirebaseTransportFactory::class => false,
            Bridge\FortySixElks\FortySixElksTransportFactory::class => false,
            Bridge\FreeMobile\FreeMobileTransportFactory::class => false,
            Bridge\GatewayApi\GatewayApiTransportFactory::class => false,
            Bridge\Github\GithubTransportFactory::class => false,
            Bridge\Gitlab\GitlabTransportFactory::class => false,
            Bridge\GoIp\GoIpTransportFactory::class => false,
            Bridge\GoogleChat\GoogleChatTransportFactory::class => false,
            Bridge\Gotify\GotifyTransportFactory::class => false,
            Bridge\GoSms\GoSmsTransportFactory::class => false,
            Bridge\Infobip\InfobipTransportFactory::class => false,
            Bridge\Iqsms\IqsmsTransportFactory::class => false,
            Bridge\Isendpro\IsendproTransportFactory::class => false,
            Bridge\Instagram\InstagramTransportFactory::class => false,
            Bridge\Jira\JiraTransportFactory::class => false,
            Bridge\KazInfoTeh\KazInfoTehTransportFactory::class => false,
            Bridge\Kudosity\KudosityTransportFactory::class => false,
            Bridge\LightSms\LightSmsTransportFactory::class => false,
            Bridge\LineBot\LineBotTransportFactory::class => false,
            Bridge\LineNotify\LineNotifyTransportFactory::class => false,
            Bridge\LinkedIn\LinkedInTransportFactory::class => false,
            Bridge\Logger\LoggerTransportFactory::class => false,
            Bridge\Lox24\Lox24TransportFactory::class => false,
            Bridge\Mailer\MailerTransportFactory::class => false,
            Bridge\Mailjet\MailjetTransportFactory::class => false,
            Bridge\Mastodon\MastodonTransportFactory::class => false,
            Bridge\Matrix\MatrixTransportFactory::class => false,
            Bridge\Mattermost\MattermostTransportFactory::class => false,
            Bridge\Mercure\MercureTransportFactory::class => false,
            Bridge\MessageBird\MessageBirdTransportFactory::class => false,
            Bridge\MessageMedia\MessageMediaTransportFactory::class => false,
            Bridge\MicrosoftTeams\MicrosoftTeamsTransportFactory::class => false,
            Bridge\Mobyt\MobytTransportFactory::class => false,
            Bridge\Novu\NovuTransportFactory::class => false,
            Bridge\Ntfy\NtfyTransportFactory::class => false,
            Bridge\Octopush\OctopushTransportFactory::class => false,
            Bridge\OneSignal\OneSignalTransportFactory::class => false,
            Bridge\OrangeSms\OrangeSmsTransportFactory::class => false,
            Bridge\OvhCloud\OvhCloudTransportFactory::class => false,
            Bridge\PagerDuty\PagerDutyTransportFactory::class => false,
            Bridge\Plivo\PlivoTransportFactory::class => false,
            Bridge\Primotexto\PrimotextoTransportFactory::class => false,
            Bridge\Prelude\PreludeTransportFactory::class => false,
            Bridge\Pushover\PushoverTransportFactory::class => false,
            Bridge\Pushy\PushyTransportFactory::class => false,
            Bridge\Redlink\RedlinkTransportFactory::class => false,
            Bridge\RingCentral\RingCentralTransportFactory::class => false,
            Bridge\RocketChat\RocketChatTransportFactory::class => false,
            Bridge\Sendberry\SendberryTransportFactory::class => false,
            Bridge\Sevenio\SevenIoTransportFactory::class => false,
            Bridge\Sipgate\SipgateTransportFactory::class => false,
            Bridge\SimpleTextin\SimpleTextinTransportFactory::class => false,
            Bridge\Sinch\SinchTransportFactory::class => false,
            Bridge\Slack\SlackTransportFactory::class => false,
            Bridge\Sms77\Sms77TransportFactory::class => false,
            Bridge\SmsBiuras\SmsBiurasTransportFactory::class => false,
            Bridge\SmsFactor\SmsFactorTransportFactory::class => false,
            Bridge\SmsProxima\SmsProximaTransportFactory::class => false,
            Bridge\Smsapi\SmsapiTransportFactory::class => false,
            Bridge\Smsbox\SmsboxTransportFactory::class => false,
            Bridge\Smsc\SmscTransportFactory::class => false,
            Bridge\Smsense\SmsenseTransportFactory::class => false,
            Bridge\Smsmode\SmsmodeTransportFactory::class => false,
            Bridge\SmsSluzba\SmsSluzbaTransportFactory::class => false,
            Bridge\SpotHit\SpotHitTransportFactory::class => false,
            Bridge\Sweego\SweegoTransportFactory::class => false,
            Bridge\Telegram\TelegramTransportFactory::class => false,
            Bridge\Telnyx\TelnyxTransportFactory::class => false,
            Bridge\Termii\TermiiTransportFactory::class => false,
            Bridge\Threads\ThreadsTransportFactory::class => false,
            Bridge\Trello\TrelloTransportFactory::class => false,
            Bridge\TurboSms\TurboSmsTransportFactory::class => false,
            Bridge\Twilio\TwilioTransportFactory::class => false,
            Bridge\Twitter\TwitterTransportFactory::class => false,
            Bridge\Unifonic\UnifonicTransportFactory::class => false,
            Bridge\Vonage\VonageTransportFactory::class => false,
            Bridge\Wayvz\WayvzTransportFactory::class => false,
            Bridge\WhatsApp\WhatsAppTransportFactory::class => false,
            Bridge\Yunpian\YunpianTransportFactory::class => false,
            Bridge\Zendesk\ZendeskTransportFactory::class => false,
            Bridge\Zulip\ZulipTransportFactory::class => false,
        ]);
    }

    #[DataProvider('schemesRequiringDependencies')]
    public function testSchemeRequiringDependencies(string $scheme, string $factoryClass, bool $multiple)
    {
        ClassExistsMock::withMockedClasses([$factoryClass => false]);

        $message = (new UnsupportedSchemeException(new Dsn($scheme.'://default')))->getMessage();
        $this->assertStringContainsString('as the bridge is not installed.', $message);
        $this->assertStringContainsString('composer require', $message);

        ClassExistsMock::withMockedClasses([$factoryClass => true]);

        $this->expectException(UnsupportedSchemeException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" scheme requires a configured "%s" factory. When using "Transport::fromDsn()" or "Transport::fromDsns()", pass it to "new Transport([$factory])" instead.', $scheme, $factoryClass));

        if ($multiple) {
            Transport::fromDsns([$scheme.'://default']);
        } else {
            Transport::fromDsn($scheme.'://default');
        }
    }

    public function testUnsupportedSchemeForInstalledBridge()
    {
        ClassExistsMock::withMockedClasses([Bridge\FakeChat\FakeChatTransportFactory::class => true]);

        $this->assertSame('The "fakechat+unknown" scheme is not supported.', (new UnsupportedSchemeException(new Dsn('fakechat+unknown://default')))->getMessage());
        $this->assertSame('The "fakechat+email" scheme is not supported; supported schemes for notifier "fakechat" are: "fakechat+logger".', (new UnsupportedSchemeException(new Dsn('fakechat+email://default'), 'fakechat', ['fakechat+logger']))->getMessage());
    }

    public static function schemesRequiringDependencies(): \Generator
    {
        foreach ([
            'fakechat+email' => Bridge\FakeChat\FakeChatTransportFactory::class,
            'fakechat+logger' => Bridge\FakeChat\FakeChatTransportFactory::class,
            'fakesms+email' => Bridge\FakeSms\FakeSmsTransportFactory::class,
            'fakesms+logger' => Bridge\FakeSms\FakeSmsTransportFactory::class,
            'logger' => Bridge\Logger\LoggerTransportFactory::class,
            'mailer' => Bridge\Mailer\MailerTransportFactory::class,
            'mercure' => Bridge\Mercure\MercureTransportFactory::class,
        ] as $scheme => $factoryClass) {
            yield $scheme.' fromDsn' => [$scheme, $factoryClass, false];
            yield $scheme.' fromDsns' => [$scheme, $factoryClass, true];
        }
    }

    #[DataProvider('messageWhereSchemeIsPartOfSchemeToPackageMapProvider')]
    public function testMessageWhereSchemeIsPartOfSchemeToPackageMap(string $scheme, string $package)
    {
        $dsn = new Dsn(\sprintf('%s://localhost', $scheme));

        $this->assertSame(
            \sprintf('Unable to send notification via "%s" as the bridge is not installed. Try running "composer require %s".', $scheme, $package),
            (new UnsupportedSchemeException($dsn))->getMessage()
        );
    }

    public static function messageWhereSchemeIsPartOfSchemeToPackageMapProvider(): \Generator
    {
        yield ['allmysms', 'symfony/all-my-sms-notifier'];
        yield ['sns', 'symfony/amazon-sns-notifier'];
        yield ['bandwidth', 'symfony/bandwidth-notifier'];
        yield ['bluesky', 'symfony/bluesky-notifier'];
        yield ['brevo', 'symfony/brevo-notifier'];
        yield ['chatwork', 'symfony/chatwork-notifier'];
        yield ['clickatell', 'symfony/clickatell-notifier'];
        yield ['clicksend', 'symfony/click-send-notifier'];
        yield ['contact-everyone', 'symfony/contact-everyone-notifier'];
        yield ['discord', 'symfony/discord-notifier'];
        yield ['engagespot', 'symfony/engagespot-notifier'];
        yield ['esendex', 'symfony/esendex-notifier'];
        yield ['expo', 'symfony/expo-notifier'];
        yield ['facebook-page', 'symfony/facebook-page-notifier'];
        yield ['fakechat', 'symfony/fake-chat-notifier'];
        yield ['fakesms', 'symfony/fake-sms-notifier'];
        yield ['farazsms', 'symfony/faraz-sms-notifier'];
        yield ['firebase', 'symfony/firebase-notifier'];
        yield ['forty-six-elks', 'symfony/forty-six-elks-notifier'];
        yield ['freemobile', 'symfony/free-mobile-notifier'];
        yield ['gatewayapi', 'symfony/gateway-api-notifier'];
        yield ['gitlab', 'symfony/gitlab-notifier'];
        yield ['googlechat', 'symfony/google-chat-notifier'];
        yield ['gotify', 'symfony/gotify-notifier'];
        yield ['infobip', 'symfony/infobip-notifier'];
        yield ['instagram', 'symfony/instagram-notifier'];
        yield ['iqsms', 'symfony/iqsms-notifier'];
        yield ['isendpro', 'symfony/isendpro-notifier'];
        yield ['jira', 'symfony/jira-notifier'];
        yield ['kaz-info-teh', 'symfony/kaz-info-teh-notifier'];
        yield ['lightsms', 'symfony/light-sms-notifier'];
        yield ['linebot', 'symfony/line-bot-notifier'];
        yield ['linenotify', 'symfony/line-notify-notifier'];
        yield ['linkedin', 'symfony/linked-in-notifier'];
        yield ['logger', 'symfony/logger-notifier'];
        yield ['lox24', 'symfony/lox24-notifier'];
        yield ['mailer', 'symfony/mailer-notifier'];
        yield ['mailjet', 'symfony/mailjet-notifier'];
        yield ['mastodon', 'symfony/mastodon-notifier'];
        yield ['matrix', 'symfony/matrix-notifier'];
        yield ['mattermost', 'symfony/mattermost-notifier'];
        yield ['mercure', 'symfony/mercure-notifier'];
        yield ['messagebird', 'symfony/message-bird-notifier'];
        yield ['messagemedia', 'symfony/message-media-notifier'];
        yield ['microsoftteams', 'symfony/microsoft-teams-notifier'];
        yield ['mobyt', 'symfony/mobyt-notifier'];
        yield ['novu', 'symfony/novu-notifier'];
        yield ['ntfy', 'symfony/ntfy-notifier'];
        yield ['octopush', 'symfony/octopush-notifier'];
        yield ['onesignal', 'symfony/one-signal-notifier'];
        yield ['orange-sms', 'symfony/orange-sms-notifier'];
        yield ['ovhcloud', 'symfony/ovh-cloud-notifier'];
        yield ['pagerduty', 'symfony/pager-duty-notifier'];
        yield ['plivo', 'symfony/plivo-notifier'];
        yield ['prelude', 'symfony/prelude-notifier'];
        yield ['primotexto', 'symfony/primotexto-notifier'];
        yield ['pushover', 'symfony/pushover-notifier'];
        yield ['redlink', 'symfony/redlink-notifier'];
        yield ['ringcentral', 'symfony/ring-central-notifier'];
        yield ['rocketchat', 'symfony/rocket-chat-notifier'];
        yield ['sendberry', 'symfony/sendberry-notifier'];
        yield ['sevenio', 'symfony/sevenio-notifier'];
        yield ['sipgate', 'symfony/sipgate-notifier'];
        yield ['simpletextin', 'symfony/simple-textin-notifier'];
        yield ['sinch', 'symfony/sinch-notifier'];
        yield ['slack', 'symfony/slack-notifier'];
        yield ['smsapi', 'symfony/smsapi-notifier'];
        yield ['smsbiuras', 'symfony/sms-biuras-notifier'];
        yield ['smsc', 'symfony/smsc-notifier'];
        yield ['sms-factor', 'symfony/sms-factor-notifier'];
        yield ['sms-proxima', 'symfony/sms-proxima-notifier'];
        yield ['smsmode', 'symfony/smsmode-notifier'];
        yield ['spothit', 'symfony/spot-hit-notifier'];
        yield ['telegram', 'symfony/telegram-notifier'];
        yield ['telnyx', 'symfony/telnyx-notifier'];
        yield ['termii', 'symfony/termii-notifier'];
        yield ['threads', 'symfony/threads-notifier'];
        yield ['trello', 'symfony/trello-notifier'];
        yield ['turbosms', 'symfony/turbo-sms-notifier'];
        yield ['twilio', 'symfony/twilio-notifier'];
        yield ['twitter', 'symfony/twitter-notifier'];
        yield ['unifonic', 'symfony/unifonic-notifier'];
        yield ['vonage', 'symfony/vonage-notifier'];
        yield ['wayvz', 'symfony/wayvz-notifier'];
        yield ['whatsapp', 'symfony/whats-app-notifier'];
        yield ['yunpian', 'symfony/yunpian-notifier'];
        yield ['zendesk', 'symfony/zendesk-notifier'];
        yield ['zulip', 'symfony/zulip-notifier'];
        yield ['goip', 'symfony/go-ip-notifier'];
        yield ['gosms', 'symfony/go-sms-notifier'];
    }

    #[DataProvider('messageWhereSchemeIsNotPartOfSchemeToPackageMapProvider')]
    public function testMessageWhereSchemeIsNotPartOfSchemeToPackageMap(string $expected, Dsn $dsn, ?string $name, array $supported)
    {
        $this->assertSame(
            $expected,
            (new UnsupportedSchemeException($dsn, $name, $supported))->getMessage()
        );
    }

    public static function messageWhereSchemeIsNotPartOfSchemeToPackageMapProvider(): \Generator
    {
        yield [
            'The "somethingElse" scheme is not supported.',
            new Dsn('somethingElse://localhost'),
            null,
            [],
        ];

        yield [
            'The "somethingElse" scheme is not supported.',
            new Dsn('somethingElse://localhost'),
            'foo',
            [],
        ];

        yield [
            'The "somethingElse" scheme is not supported; supported schemes for notifier "one" are: "one", "two".',
            new Dsn('somethingElse://localhost'),
            'one',
            ['one', 'two'],
        ];
    }
}
