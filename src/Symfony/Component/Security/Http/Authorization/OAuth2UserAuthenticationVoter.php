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

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\AccessTokenAuthenticator;

/**
 * Grants access when the user authentication behind the access token meets what an attribute requires.
 *
 * "OAUTH2_ACR(phrh phr)" requires the "acr" of the token to be one of the listed classes, compared exactly.
 * "OAUTH2_MAX_AGE(300)" requires the "auth_time" of the token to be at most 300 seconds old; one in the future counts as now.
 * Both are read from the attributes AccessTokenAuthenticator fills in.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc9470
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
class OAuth2UserAuthenticationVoter implements CacheableVoterInterface
{
    /**
     * The key of {@see Vote::$extraData} under which a denying vote lists the classes the denied attributes accept.
     *
     * @internal
     */
    public const REQUIRED_ACR_VALUES = 'oauth2_required_acr_values';

    /**
     * The key of {@see Vote::$extraData} under which a denying vote gives the smallest age the denied attributes accept.
     *
     * @internal
     */
    public const REQUIRED_MAX_AGE = 'oauth2_required_max_age';

    private const ACR_PREFIX = 'OAUTH2_ACR(';
    private const MAX_AGE_PREFIX = 'OAUTH2_MAX_AGE(';

    public function __construct(
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Reads the classes an "OAUTH2_ACR(...)" attribute accepts, in order of preference.
     *
     * @return string[]|null null when the attribute is not one of them or lists no class
     *
     * @internal
     */
    public static function getRequiredAcrValues(string $attribute): ?array
    {
        if (null === $values = self::getArgument($attribute, self::ACR_PREFIX)) {
            return null;
        }

        return preg_split('/\s+/', $values, -1, \PREG_SPLIT_NO_EMPTY) ?: null;
    }

    /**
     * Reads the number of seconds an "OAUTH2_MAX_AGE(...)" attribute accepts.
     *
     * @return int|null null when the attribute is not one of them or holds no non-negative integer
     *
     * @internal
     */
    public static function getRequiredMaxAge(string $attribute): ?int
    {
        if (null === $maxAge = self::getArgument($attribute, self::MAX_AGE_PREFIX)) {
            return null;
        }

        return preg_match('/^\s*(\d+)\s*$/D', $maxAge, $matches) ? (int) $matches[1] : null;
    }

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $result = VoterInterface::ACCESS_ABSTAIN;
        $acr = $token->hasAttribute(AccessTokenAuthenticator::ACR_ATTRIBUTE) ? $token->getAttribute(AccessTokenAuthenticator::ACR_ATTRIBUTE) : null;
        $authTime = $token->hasAttribute(AccessTokenAuthenticator::AUTH_TIME_ATTRIBUTE) ? $token->getAttribute(AccessTokenAuthenticator::AUTH_TIME_ATTRIBUTE) : null;
        $authTime = \is_int($authTime) || \is_float($authTime) && is_finite($authTime) ? $authTime : null;
        $deniedAcrValues = [];
        $deniedMaxAges = [];

        foreach ($attributes as $attribute) {
            if (!\is_string($attribute)) {
                continue;
            }

            if (null !== $acrValues = self::getRequiredAcrValues($attribute)) {
                $result = VoterInterface::ACCESS_DENIED;

                if (\in_array($acr, $acrValues, true)) {
                    $vote?->addReason(\sprintf('The access token was authenticated under "%s".', $acr));

                    return VoterInterface::ACCESS_GRANTED;
                }

                $deniedAcrValues[] = $acrValues;
            } elseif (null !== $maxAge = self::getRequiredMaxAge($attribute)) {
                $result = VoterInterface::ACCESS_DENIED;

                if (null !== $authTime && ($this->clock?->now()->getTimestamp() ?? time()) - $authTime <= $maxAge) {
                    $vote?->addReason(\sprintf('The user authenticated within the last %d seconds.', $maxAge));

                    return VoterInterface::ACCESS_GRANTED;
                }

                $deniedMaxAges[] = $maxAge;
            }
        }

        if (VoterInterface::ACCESS_DENIED !== $result || !$vote) {
            return $result;
        }

        if ($deniedAcrValues) {
            $acrValues = array_values(array_unique(array_merge(...$deniedAcrValues)));
            $vote->addReason(\is_string($acr) ? \sprintf('The access token was authenticated under "%s", none of %s.', $acr, implode(', ', $acrValues)) : 'The access token does not tell how the user authenticated.');
            $vote->extraData[self::REQUIRED_ACR_VALUES] = $acrValues;
        }

        if ($deniedMaxAges) {
            $maxAge = min($deniedMaxAges);
            $vote->addReason(null !== $authTime ? \sprintf('The user did not authenticate within the last %d seconds.', $maxAge) : 'The access token does not tell when the user authenticated.');
            $vote->extraData[self::REQUIRED_MAX_AGE] = $maxAge;
        }

        return $result;
    }

    public function supportsAttribute(string $attribute): bool
    {
        return str_starts_with($attribute, self::ACR_PREFIX) || str_starts_with($attribute, self::MAX_AGE_PREFIX);
    }

    public function supportsType(string $subjectType): bool
    {
        return true;
    }

    private static function getArgument(string $attribute, string $prefix): ?string
    {
        if (!str_starts_with($attribute, $prefix) || !str_ends_with($attribute, ')')) {
            return null;
        }

        return substr($attribute, \strlen($prefix), -1);
    }
}
