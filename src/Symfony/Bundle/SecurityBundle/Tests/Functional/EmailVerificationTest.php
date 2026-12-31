<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\EmailVerificationBundle\Controller\EmailVerificationController;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class EmailVerificationTest extends AbstractWebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EmailVerificationController $controller;

    protected function setUp(): void
    {
        self::mockTime('2037-01-01 00:00:00 UTC');

        $this->client = $this->createClient(['test_case' => 'EmailVerification', 'root_config' => 'config.yml']);
        $this->client->disableReboot();
        $this->controller = self::getContainer()->get(EmailVerificationController::class);
    }

    public function testChangingAnEmail()
    {
        $this->client->request('POST', '/change-email', ['email' => 'new@example.com']);
        $this->assertSame('old@example.com', $this->controller->email);

        self::mockTime('+60 minutes');
        $this->client->request('GET', $this->controller->emails[0]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('new@example.com', $this->controller->email);

        $this->client->request('GET', $this->controller->emails[0]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testALinkDoesNotVerifyAnotherAddress()
    {
        $this->client->request('POST', '/change-email', ['email' => 'jane@example.com']);
        $this->client->request('POST', '/change-email', ['email' => 'victim@example.com']);

        $this->client->request('GET', $this->controller->emails[0]);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('old@example.com', $this->controller->email);
    }

    public function testAnExpiredLinkIsNotFound()
    {
        $this->client->request('POST', '/change-email', ['email' => 'new@example.com']);
        self::mockTime('+61 minutes');

        $this->client->request('GET', $this->controller->emails[0]);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('old@example.com', $this->controller->email);
    }
}
