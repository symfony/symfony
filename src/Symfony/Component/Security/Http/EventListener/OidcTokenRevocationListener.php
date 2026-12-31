<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Revokes the token of an OIDC login at the provider when the user logs out (RFC 7009).
 *
 * The refresh token is revoked when there is one, the access token otherwise. The token is
 * picked on logout and revoked once the response is sent, and a failure is only logged.
 * Listen to LogoutEvent on the dispatcher of the firewall, and to kernel.terminate.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7009
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
final class OidcTokenRevocationListener implements ResetInterface
{
    /**
     * The token picked on logout, kept until the response is sent.
     */
    private ?string $token = null;

    private string $tokenTypeHint = 'refresh_token';

    /**
     * @param string $firewallName The firewall whose provider issued the tokens
     */
    public function __construct(
        private readonly OidcClientInterface $client,
        private readonly string $firewallName,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Picks the token to revoke, unless the security token was created by another firewall.
     */
    public function onLogout(LogoutEvent $event): void
    {
        $token = $event->getToken();

        if (null === $token || !method_exists($token, 'getFirewallName') || $this->firewallName !== $token->getFirewallName()) {
            return;
        }

        foreach (['refresh_token', 'access_token'] as $tokenTypeHint) {
            $value = $token->hasAttribute('oauth2_'.$tokenTypeHint) ? $token->getAttribute('oauth2_'.$tokenTypeHint) : null;

            if (\is_string($value) && '' !== $value) {
                $this->token = $value;
                $this->tokenTypeHint = $tokenTypeHint;

                return;
            }
        }
    }

    /**
     * Revokes the token picked on logout, once the response is sent.
     */
    public function onKernelTerminate(): void
    {
        if (null === $token = $this->token) {
            return;
        }

        $tokenTypeHint = $this->tokenTypeHint;
        $this->reset();

        $this->revoke($token, $tokenTypeHint);
    }

    public function reset(): void
    {
        $this->token = null;
        $this->tokenTypeHint = 'refresh_token';
    }

    /**
     * Only the status code counts, RFC 7009, Section 2.2 answering 200 even for a token that is no longer valid.
     */
    private function revoke(#[\SensitiveParameter] string $token, string $tokenTypeHint): void
    {
        try {
            $response = $this->client->request('revocation_endpoint', ['token' => $token, 'token_type_hint' => $tokenTypeHint]);

            if (200 === $statusCode = $response->getStatusCode()) {
                return;
            }
        } catch (AuthenticationException|HttpClientExceptionInterface $e) {
            $this->logger?->warning('Could not revoke the OIDC {token_type_hint} at logout.', ['token_type_hint' => $tokenTypeHint, 'exception' => $e]);

            return;
        }

        $error = self::getError($response);
        $message = null === $error
            ? 'The OIDC provider refused to revoke the {token_type_hint} with status {status_code}.'
            : 'The OIDC provider refused to revoke the {token_type_hint} with status {status_code} and error "{error}".';

        $this->logger?->warning($message, ['token_type_hint' => $tokenTypeHint, 'status_code' => $statusCode, 'error' => $error]);
    }

    /**
     * Returns the "error" of RFC 7009, Section 2.2.1, or null when the response does not carry one.
     */
    private static function getError(ResponseInterface $response): ?string
    {
        try {
            $error = $response->toArray(false)['error'] ?? null;
        } catch (HttpClientExceptionInterface) {
            return null;
        }

        return \is_string($error) && '' !== $error ? $error : null;
    }
}
