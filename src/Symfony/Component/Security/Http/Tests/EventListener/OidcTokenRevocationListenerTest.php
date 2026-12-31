<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClient;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\EventListener\DefaultLogoutListener;
use Symfony\Component\Security\Http\EventListener\OidcTokenRevocationListener;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretBasic;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

class OidcTokenRevocationListenerTest extends TestCase
{
    private const CONFIGURATION = [
        'token_endpoint' => 'https://provider.example.com/token',
        'revocation_endpoint' => 'https://provider.example.com/revoke',
    ];

    /**
     * @var list<array{string, string, array<string, mixed>}>
     */
    private array $requests = [];

    /**
     * @var array<string, string|false>
     */
    private array $iniSettings = [];

    /**
     * Keeps the arguments of each frame whole in exception traces, as a development setup does,
     * so that a token passed as an argument shows in a logged trace.
     */
    protected function setUp(): void
    {
        $this->iniSettings = [
            'zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
            'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '1000000'),
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->iniSettings as $name => $value) {
            ini_set($name, $value);
        }
    }

    public function testTheRefreshTokenIsRevokedOnceTheResponseIsSent()
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $event = $this->logout($listener, self::createToken('main', 'access-123', 'refresh-123'));

        $this->assertSame([], $this->requests);

        $listener->onKernelTerminate();

        $revocations = $this->getRevocationRequests();
        $this->assertCount(1, $revocations);
        [$method, $url, $options] = $revocations[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://provider.example.com/revoke', $url);
        $this->assertSame(['client_id' => 'client-id', 'token' => 'refresh-123', 'token_type_hint' => 'refresh_token'], self::parseBody($options));
        $this->assertContains('Authorization: Basic '.base64_encode('client-id:client-secret'), $options['headers']);
        $this->assertTrue($event->getResponse()->isRedirect('http://localhost/logged-out'));
    }

    public function testTheAccessTokenIsRevokedWithoutARefreshToken()
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $this->logout($listener, self::createToken('main', 'access-123', null));
        $listener->onKernelTerminate();

        $revocations = $this->getRevocationRequests();
        $this->assertCount(1, $revocations);
        $this->assertSame(['client_id' => 'client-id', 'token' => 'access-123', 'token_type_hint' => 'access_token'], self::parseBody($revocations[0][2]));
    }

    #[DataProvider('provideTokensWithNothingToRevoke')]
    public function testNothingIsRevokedForATokenWithNothingToRevoke(?TokenInterface $token)
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $event = $this->logout($listener, $token);
        $listener->onKernelTerminate();

        $this->assertSame([], $this->requests);
        $this->assertTrue($event->getResponse()->isRedirect('http://localhost/logged-out'));
    }

    /**
     * A remember-me login and a login made through another authenticator carry no OAuth token,
     * and a token of another firewall carries the tokens of another provider.
     */
    public static function provideTokensWithNothingToRevoke(): iterable
    {
        yield 'no token' => [null];
        yield 'no token issued' => [self::createToken('main', null, null)];
        yield 'empty tokens' => [self::createToken('main', '', '')];
        yield 'remember-me' => [new RememberMeToken(new InMemoryUser('john', null), 'main')];
        yield 'another firewall' => [self::createToken('admin', 'access-123', 'refresh-123')];
        yield 'no firewall' => [new NullToken()];
    }

    public function testNothingIsRevokedWithoutALogout()
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $listener->onKernelTerminate();

        $this->assertSame([], $this->requests);
    }

    public function testTheTokenIsRevokedOnce()
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $this->logout($listener, self::createToken('main', 'access-123', 'refresh-123'));
        $listener->onKernelTerminate();
        $listener->onKernelTerminate();

        $this->assertCount(1, $this->getRevocationRequests());
    }

    public function testResetForgetsThePickedToken()
    {
        $listener = $this->createListener(self::CONFIGURATION, new MockResponse('', ['http_code' => 200]));

        $this->logout($listener, self::createToken('main', 'access-123', 'refresh-123'));
        $listener->reset();
        $listener->onKernelTerminate();

        $this->assertSame([], $this->requests);
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideFailures')]
    public function testAFailureIsOnlyLogged(array $configuration, MockResponse $response, string $message, array $context)
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<array{mixed, string, array<string, mixed>}>
             */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $listener = $this->createListener($configuration, $response, $logger);

        $event = $this->logout($listener, self::createToken('main', 'access-123', 'refresh-123'));
        $logoutResponse = $event->getResponse();
        $listener->onKernelTerminate();

        $this->assertCount(1, $logger->records);
        [$level, $loggedMessage, $loggedContext] = $logger->records[0];
        $this->assertSame(LogLevel::WARNING, $level);
        $this->assertSame($message, $loggedMessage);
        $this->assertSame($context, array_intersect_key($loggedContext, $context));
        $this->assertStringNotContainsString('refresh-123', self::render($logger->records));
        $this->assertSame($logoutResponse, $event->getResponse());
        $this->assertTrue($logoutResponse->isRedirect('http://localhost/logged-out'));
    }

    public static function provideFailures(): iterable
    {
        yield 'network' => [self::CONFIGURATION, new MockResponse('', ['error' => 'Connection refused']), 'Could not revoke the OIDC {token_type_hint} at logout.', ['token_type_hint' => 'refresh_token']];
        yield 'refused token type' => [self::CONFIGURATION, new JsonMockResponse(['error' => 'unsupported_token_type'], ['http_code' => 400]), 'The OIDC provider refused to revoke the {token_type_hint} with status {status_code} and error "{error}".', ['token_type_hint' => 'refresh_token', 'status_code' => 400, 'error' => 'unsupported_token_type']];
        yield 'unavailable' => [self::CONFIGURATION, new MockResponse('<html>Service Unavailable</html>', ['http_code' => 503]), 'The OIDC provider refused to revoke the {token_type_hint} with status {status_code}.', ['token_type_hint' => 'refresh_token', 'status_code' => 503, 'error' => null]];
        yield 'no endpoint' => [['token_endpoint' => 'https://provider.example.com/token'], new MockResponse('', ['http_code' => 200]), 'Could not revoke the OIDC {token_type_hint} at logout.', ['token_type_hint' => 'refresh_token']];
        yield 'plain HTTP endpoint' => [['revocation_endpoint' => 'http://provider.example.com/revoke'] + self::CONFIGURATION, new MockResponse('', ['http_code' => 200]), 'Could not revoke the OIDC {token_type_hint} at logout.', ['token_type_hint' => 'refresh_token']];
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createListener(array $configuration, MockResponse $revocationResponse, ?AbstractLogger $logger = null): OidcTokenRevocationListener
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($configuration, $revocationResponse): MockResponse {
            $this->requests[] = [$method, $url, $options];

            return str_ends_with($url, '/.well-known/openid-configuration') ? new JsonMockResponse($configuration) : $revocationResponse;
        });
        $discovery = new OidcDiscovery($httpClient, new ArrayAdapter(), 'https://provider.example.com/.well-known/openid-configuration');

        return new OidcTokenRevocationListener(new OidcClient($httpClient, $discovery, 'client-id', new ClientSecretBasic('client-secret')), 'main', $logger);
    }

    private function logout(OidcTokenRevocationListener $listener, ?TokenInterface $token): LogoutEvent
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new DefaultLogoutListener(new HttpUtils(), '/logged-out'));
        $dispatcher->addListener(LogoutEvent::class, $listener->onLogout(...));

        return $dispatcher->dispatch(new LogoutEvent(Request::create('/logout'), $token));
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function getRevocationRequests(): array
    {
        return array_values(array_filter($this->requests, static fn (array $request): bool => !str_ends_with($request[1], '/.well-known/openid-configuration')));
    }

    private static function createToken(string $firewallName, ?string $accessToken, ?string $refreshToken): PostAuthenticationToken
    {
        $token = new PostAuthenticationToken(new InMemoryUser('john', null), $firewallName, ['ROLE_USER']);
        $token->setAttribute('oauth2_access_token', $accessToken);
        $token->setAttribute('oauth2_refresh_token', $refreshToken);

        return $token;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function parseBody(array $options): array
    {
        parse_str($options['body'], $body);

        return $body;
    }

    /**
     * Renders the records as a log handler writes them, exceptions with their trace.
     *
     * @param list<array{mixed, string, array<string, mixed>}> $records
     */
    private static function render(array $records): string
    {
        $rendered = '';
        array_walk_recursive($records, static function (mixed $value) use (&$rendered): void {
            for (; $value instanceof \Throwable; $value = $value->getPrevious()) {
                $rendered .= $value::class.': '.$value->getMessage()."\n".$value->getTraceAsString()."\n";
            }

            if (\is_scalar($value)) {
                $rendered .= $value."\n";
            }
        });

        return $rendered;
    }
}
