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

use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\Doctrine\Security\ResetPassword\DoctrineResetPasswordRequestStorage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\ResetPasswordBundle\Controller\ResetPasswordController;
use Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\ResetPasswordBundle\Security\UserProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\ResetPassword\Exception\InvalidResetPasswordTokenException;

#[RequiresPhpExtension('pdo_sqlite')]
class ResetPasswordTest extends AbstractWebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        self::mockTime('2037-01-01 00:00:00 UTC');

        $this->startApp('config.yml');
    }

    public function testResettingAPassword()
    {
        $this->client->request('POST', '/forgot-password', ['email' => 'jane@example.com']);
        $this->assertCount(1, $links = $this->getSentLinks());

        $this->client->request('GET', $links[0]);
        $this->assertResponseRedirects('/reset-password');

        $this->client->followRedirect();
        $this->assertSame('Choose a new password.', $this->client->getResponse()->getContent());

        $this->client->request('POST', '/reset-password', ['password' => 'new-password']);
        $this->assertSame('Password changed.', $this->client->getResponse()->getContent());
        $this->assertSame('new-password', $this->getPassword());

        $this->client->request('GET', '/reset-password');
        $this->assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/forgot-password', ['email' => 'jane@example.com']);
        $this->assertCount(2, $this->getSentLinks());
    }

    public function testTheResponseDoesNotTellWhetherTheAccountExists()
    {
        $responses = [];
        foreach (['jane@example.com', 'jane@example.com', 'nobody@example.com'] as $email) {
            $this->client->request('POST', '/forgot-password', ['email' => $email]);
            $responses[] = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()];
        }

        $this->assertSame([200, 'If this account exists, an email has been sent.'], $responses[0]);
        $this->assertSame($responses[0], $responses[1]);
        $this->assertSame($responses[0], $responses[2]);
        $this->assertCount(1, $this->getSentLinks());
    }

    public function testAnExpiredLinkIsNotFound()
    {
        $this->client->request('POST', '/forgot-password', ['email' => 'jane@example.com']);
        self::mockTime('+61 minutes');

        $this->client->request('GET', $this->getSentLinks()[0]);
        $this->client->followRedirect();

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame('old-password', $this->getPassword());
    }

    public function testThrottlingHasItsOwnStatusCodeWhenItIsNotCaught()
    {
        $this->client->request('POST', '/invite', ['email' => 'jane@example.com']);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/invite', ['email' => 'jane@example.com']);
        $this->assertResponseStatusCodeSame(429);
    }

    #[TestWith(['app.admins_token_manager'])]
    #[TestWith(['app.partners_token_manager'])]
    public function testALinkOnlyWorksWithTheManagerThatCreatedIt(string $otherManager)
    {
        $this->startApp('named_managers.yml');
        $this->client->request('POST', '/forgot-password', ['email' => 'jane@example.com']);
        $token = basename($this->getSentLinks()[0]);

        $this->expectException(InvalidResetPasswordTokenException::class);

        self::getContainer()->get($otherManager)->validateToken($token);
    }

    public function testUsersOfDifferentManagersCanHaveTheSameIdentifier()
    {
        $this->startApp('named_managers.yml');
        $adminManager = self::getContainer()->get('app.admins_token_manager');
        $admin = self::getContainer()->get('app.admin_provider')->loadUserByIdentifier('jane@example.com');

        $this->client->request('POST', '/forgot-password', ['email' => 'jane@example.com']);
        $adminToken = $adminManager->createToken($admin)->getToken();

        $this->client->request('GET', $this->getSentLinks()[0]);
        $this->client->request('POST', '/reset-password', ['password' => 'new-password']);
        $this->assertSame('new-password', $this->getPassword());

        $this->assertSame($admin, $adminManager->validateToken($adminToken));
        $this->assertSame('old-password', $admin->getPassword());
    }

    private function startApp(string $rootConfig): void
    {
        self::ensureKernelShutdown();
        $this->client = $this->createClient(['test_case' => 'ResetPassword', 'root_config' => $rootConfig]);
        $this->client->disableReboot();

        $connection = self::getContainer()->get('database_connection');
        $schema = (new DoctrineResetPasswordRequestStorage($connection))->configureSchema(new Schema(), $connection, static fn () => true);
        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }
    }

    private function getSentLinks(): array
    {
        return self::getContainer()->get(ResetPasswordController::class)->emails;
    }

    private function getPassword(): string
    {
        return self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('jane@example.com')->getPassword();
    }
}
