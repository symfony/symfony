<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Mailer\Bridge\AhaSend\Transport\AhaSendTransportFactory;
use Symfony\Component\Mailer\Bridge\Amazon\Transport\SesTransportFactory;
use Symfony\Component\Mailer\Bridge\Azure\Transport\AzureTransportFactory;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Bridge\Cloudflare\Transport\CloudflareTransportFactory;
use Symfony\Component\Mailer\Bridge\Galantis\Transport\GalantisTransportFactory;
use Symfony\Component\Mailer\Bridge\Google\Transport\GmailTransportFactory;
use Symfony\Component\Mailer\Bridge\Groundmail\Transport\GroundmailTransportFactory;
use Symfony\Component\Mailer\Bridge\Infobip\Transport\InfobipTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailchimp\Transport\MandrillTransportFactory;
use Symfony\Component\Mailer\Bridge\MailerSend\Transport\MailerSendTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailjet\Transport\MailjetTransportFactory;
use Symfony\Component\Mailer\Bridge\MailKite\Transport\MailKiteTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailomat\Transport\MailomatTransportFactory;
use Symfony\Component\Mailer\Bridge\MailPace\Transport\MailPaceTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailtrap\Transport\MailtrapTransportFactory;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwayTransportFactory;
use Symfony\Component\Mailer\Bridge\MicrosoftGraph\Transport\MicrosoftGraphTransportFactory;
use Symfony\Component\Mailer\Bridge\Postal\Transport\PostalTransportFactory;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\PostmarkTransportFactory;
use Symfony\Component\Mailer\Bridge\PufferPost\Transport\PufferPostTransportFactory;
use Symfony\Component\Mailer\Bridge\Resend\Transport\ResendTransportFactory;
use Symfony\Component\Mailer\Bridge\Scaleway\Transport\ScalewayTransportFactory;
use Symfony\Component\Mailer\Bridge\Sendgrid\Transport\SendgridTransportFactory;
use Symfony\Component\Mailer\Bridge\Sendly\Transport\SendlyTransportFactory;
use Symfony\Component\Mailer\Bridge\Sendora\Transport\SendoraTransportFactory;
use Symfony\Component\Mailer\Bridge\SendPulse\Transport\SendPulseTransportFactory;
use Symfony\Component\Mailer\Bridge\Sweego\Transport\SweegoTransportFactory;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoTransportFactory;
use Symfony\Component\Mailer\Bridge\TurboSmtp\Transport\TurboSmtpTransportFactory;
use Symfony\Component\Mailer\Bridge\ZohoCpaas\Transport\ZohoCpaasTransportFactory;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\NativeTransportFactory;
use Symfony\Component\Mailer\Transport\NullTransportFactory;
use Symfony\Component\Mailer\Transport\SendmailTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('mailer.transport_factory.abstract', AbstractTransportFactory::class)
            ->abstract()
            ->args([
                service('event_dispatcher'),
                service('http_client')->ignoreOnInvalid(),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'mailer']);

    $factories = [
        'ahasend' => AhaSendTransportFactory::class,
        'amazon' => SesTransportFactory::class,
        'azure' => AzureTransportFactory::class,
        'brevo' => BrevoTransportFactory::class,
        'cloudflare' => CloudflareTransportFactory::class,
        'galantis' => GalantisTransportFactory::class,
        'gmail' => GmailTransportFactory::class,
        'groundmail' => GroundmailTransportFactory::class,
        'infobip' => InfobipTransportFactory::class,
        'mailchimp' => MandrillTransportFactory::class,
        'mailersend' => MailerSendTransportFactory::class,
        'mailgun' => MailgunTransportFactory::class,
        'mailjet' => MailjetTransportFactory::class,
        'mailkite' => MailKiteTransportFactory::class,
        'mailomat' => MailomatTransportFactory::class,
        'mailpace' => MailPaceTransportFactory::class,
        'microsoftgraph' => MicrosoftGraphTransportFactory::class,
        'native' => NativeTransportFactory::class,
        'null' => NullTransportFactory::class,
        'postal' => PostalTransportFactory::class,
        'postmark' => PostmarkTransportFactory::class,
        'pufferpost' => PufferPostTransportFactory::class,
        'mailtrap' => MailtrapTransportFactory::class,
        'mailway' => MailwayTransportFactory::class,
        'resend' => ResendTransportFactory::class,
        'scaleway' => ScalewayTransportFactory::class,
        'sendgrid' => SendgridTransportFactory::class,
        'sendly' => SendlyTransportFactory::class,
        'sendpulse' => SendPulseTransportFactory::class,
        'sendmail' => SendmailTransportFactory::class,
        'sendora' => SendoraTransportFactory::class,
        'smtp' => EsmtpTransportFactory::class,
        'sweego' => SweegoTransportFactory::class,
        'teneo' => TeneoTransportFactory::class,
        'turbosmtp' => TurboSmtpTransportFactory::class,
        'zohocpaas' => ZohoCpaasTransportFactory::class,
    ];

    foreach ($factories as $name => $class) {
        $container->services()
            ->set('mailer.transport_factory.'.$name, $class)
                ->parent('mailer.transport_factory.abstract')
                ->tag('mailer.transport_factory');
    }
};
