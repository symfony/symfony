<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Authorization;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\AccessToken\SenderConstraintInterface;

/**
 * Answers the RFC 6750 §3.1 "insufficient_scope" challenge when access was denied for a missing OAuth2 scope.
 *
 * A denial of "OAUTH2_ACR(...)" or "OAUTH2_MAX_AGE(...)" gets the RFC 9470 "insufficient_user_authentication"
 * challenge instead, which also names the missing scopes, so that one authorization request can fix both.
 *
 * Any other access denial is handed to the handler the application configured,
 * or left to the regular handling when it configured none, so that a firewall mixing scopes with roles
 * keeps answering the latter the way the application asked for.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc6750#section-3.1
 * @see https://datatracker.ietf.org/doc/html/rfc9470#section-3
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
class InsufficientScopeAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    /**
     * The description RFC 6750 §3.1 gives for the "insufficient_scope" error code.
     */
    private const ERROR_DESCRIPTION = 'The request requires higher privileges than provided by the access token.';

    /**
     * The description RFC 9470 §3 gives for the "insufficient_user_authentication" error code.
     */
    private const USER_AUTHENTICATION_ERROR_DESCRIPTION = 'The authentication event associated with the access token presented with the request does not meet the authentication requirements of the protected resource.';

    /**
     * @param SenderConstraintInterface|null $senderConstraint What the firewall binds its access tokens to, which
     *                                                         names the scheme of this challenge as it names the
     *                                                         one of a 401 (RFC 9449, Section 7.1)
     */
    public function __construct(
        private ?string $realm = null,
        private ?AccessDeniedHandlerInterface $inner = null,
        private ?string $resourceMetadataUri = null,
        private ?SenderConstraintInterface $senderConstraint = null,
    ) {
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        $attributes = $accessDeniedException->getAttributes();
        $votes = $accessDeniedException->getAccessDecision()->votes ?? [];
        $scopes = self::getRequiredScopes($attributes) ?: self::getDeniedScopes($votes);
        [$acrValues, $maxAges] = self::getRequiredAuthentication($attributes);

        if (!$acrValues && !$maxAges) {
            [$acrValues, $maxAges] = self::getDeniedAuthentication($votes);
        }

        if ($acrValues || $maxAges) {
            return new Response(
                self::USER_AUTHENTICATION_ERROR_DESCRIPTION,
                Response::HTTP_UNAUTHORIZED,
                [
                    'Content-Type' => 'text/plain',
                    'WWW-Authenticate' => $this->getAuthenticateHeader($request, 'insufficient_user_authentication', self::USER_AUTHENTICATION_ERROR_DESCRIPTION, $scopes, [
                        'acr_values' => implode(' ', array_unique($acrValues)),
                        'max_age' => $maxAges ? (string) min($maxAges) : null,
                    ]),
                ]
            );
        }

        if (!$scopes) {
            return $this->inner?->handle($request, $accessDeniedException);
        }

        return new Response(
            self::ERROR_DESCRIPTION,
            Response::HTTP_FORBIDDEN,
            [
                'Content-Type' => 'text/plain',
                'WWW-Authenticate' => $this->getAuthenticateHeader($request, 'insufficient_scope', self::ERROR_DESCRIPTION, $scopes),
            ]
        );
    }

    /**
     * Reads the scopes the denying OAuth2 votes list, down to the checks a denying expression or closure made, for a denial whose attributes require none.
     *
     * @param Vote[] $votes
     *
     * @return string[]
     */
    private static function getDeniedScopes(array $votes): array
    {
        $scopes = [];
        foreach ($votes as $vote) {
            if (VoterInterface::ACCESS_DENIED !== $vote->result) {
                continue;
            }

            $scopes = array_merge($scopes, $vote->extraData[OAuth2ScopeVoter::REQUIRED_SCOPES] ?? [], self::getDeniedScopes($vote->nestedVotes));
        }

        return $scopes;
    }

    /**
     * Reads the scopes the denied attributes require.
     *
     * @return string[]
     */
    private static function getRequiredScopes(array $attributes): array
    {
        $scopes = [];
        foreach ($attributes as $attribute) {
            if (\is_string($attribute) && null !== $requiredScopes = OAuth2ScopeVoter::getRequiredScopes($attribute)) {
                $scopes = array_merge($scopes, $requiredScopes);
            }
        }

        return $scopes;
    }

    /**
     * Reads the classes and the ages the denying votes accept, down to the checks a denying expression or closure made, for a denial whose attributes require none.
     *
     * @param Vote[] $votes
     *
     * @return array{string[], int[]}
     */
    private static function getDeniedAuthentication(array $votes): array
    {
        $acrValues = [];
        $maxAges = [];
        foreach ($votes as $vote) {
            if (VoterInterface::ACCESS_DENIED !== $vote->result) {
                continue;
            }

            [$nestedAcrValues, $nestedMaxAges] = self::getDeniedAuthentication($vote->nestedVotes);
            $acrValues = array_merge($acrValues, $vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_ACR_VALUES] ?? [], $nestedAcrValues);
            $maxAges = array_merge($maxAges, isset($vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE]) ? [$vote->extraData[OAuth2UserAuthenticationVoter::REQUIRED_MAX_AGE]] : [], $nestedMaxAges);
        }

        return [$acrValues, $maxAges];
    }

    /**
     * Reads the classes and the ages the denied attributes accept.
     *
     * @return array{string[], int[]}
     */
    private static function getRequiredAuthentication(array $attributes): array
    {
        $acrValues = [];
        $maxAges = [];
        foreach ($attributes as $attribute) {
            if (!\is_string($attribute)) {
                continue;
            }

            if (null !== $requiredAcrValues = OAuth2UserAuthenticationVoter::getRequiredAcrValues($attribute)) {
                $acrValues = array_merge($acrValues, $requiredAcrValues);
            } elseif (null !== $maxAge = OAuth2UserAuthenticationVoter::getRequiredMaxAge($attribute)) {
                $maxAges[] = $maxAge;
            }
        }

        return [$acrValues, $maxAges];
    }

    /**
     * RFC 9728 §5.1 does not restrict "resource_metadata" to a 401, and a client denied for a
     * missing scope is the one that most needs to find the authorization server again. A denial
     * is no failure of the proof of possession, so the sender constraint only names the scheme.
     *
     * @param string[]                   $scopes
     * @param array<string, string|null> $parameters
     *
     * @see https://datatracker.ietf.org/doc/html/rfc6750#section-3
     * @see https://datatracker.ietf.org/doc/html/rfc9728#section-5.1
     */
    private function getAuthenticateHeader(Request $request, string $error, string $errorDescription, array $scopes, array $parameters = []): string
    {
        [$scheme] = $this->senderConstraint?->getChallenge(null) ?? ['Bearer'];

        $data = [
            'realm' => $this->realm,
            'error' => $error,
            'error_description' => $errorDescription,
            'scope' => implode(' ', array_unique($scopes)),
            'resource_metadata' => match (true) {
                null === $this->resourceMetadataUri => null,
                str_starts_with($this->resourceMetadataUri, '/') => $request->getUriForPath($this->resourceMetadataUri),
                default => $this->resourceMetadataUri,
            },
        ];
        $values = [];
        foreach ($data + $parameters as $k => $v) {
            if (null === $v || '' === $v) {
                continue;
            }
            $values[] = \sprintf('%s="%s"', $k, $v);
        }

        return \sprintf('%s %s', $scheme, implode(',', $values));
    }
}
