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

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\AccessTokenAuthenticator;

/**
 * Grants access when the access token carries the role, the group or the entitlement an attribute requires.
 *
 * "OAUTH2_ROLE(admin)", "OAUTH2_GROUP(staff)" and "OAUTH2_ENTITLEMENT(reports)" each require one value of the
 * "roles", "groups" or "entitlements" claim, which RFC 9068 Section 2.2.3.1 takes from SCIM. Everything between
 * the parentheses is the value, spaces included, since SCIM gives these values no syntax. Requiring several values
 * takes one check for each, such as one #[IsGranted] each, and requiring any of them takes an expression:
 * "is_granted('OAUTH2_ROLE(admin)') or is_granted('OAUTH2_GROUP(staff)')".
 *
 * A value is a string, or the "value" of a SCIM multi-valued attribute (RFC 7643, Section 2.4). Its "display" is a
 * label and is never matched. The claims are read from the attribute AccessTokenAuthenticator fills in.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc9068#section-2.2.3.1
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
class OAuth2ClaimVoter implements CacheableVoterInterface
{
    private const CLAIMS = [
        'OAUTH2_ROLE(' => 'roles',
        'OAUTH2_GROUP(' => 'groups',
        'OAUTH2_ENTITLEMENT(' => 'entitlements',
    ];

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $result = VoterInterface::ACCESS_ABSTAIN;
        $missing = [];

        foreach ($attributes as $attribute) {
            if (!\is_string($attribute) || null === $required = self::getRequiredValue($attribute)) {
                continue;
            }

            [$claim, $value] = $required;
            $result = VoterInterface::ACCESS_DENIED;

            if (\in_array($value, self::getValues($token, $claim), true)) {
                $vote?->addReason(\sprintf('The "%s" claim of the access token holds "%s".', $claim, $value));

                return VoterInterface::ACCESS_GRANTED;
            }

            $missing[] = \sprintf('"%s" in its "%s" claim', $value, $claim);
        }

        if (VoterInterface::ACCESS_DENIED === $result) {
            $vote?->addReason(\sprintf('The access token does not hold %s.', implode(', ', $missing)));
        }

        return $result;
    }

    public function supportsAttribute(string $attribute): bool
    {
        foreach (self::CLAIMS as $prefix => $claim) {
            if (str_starts_with($attribute, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function supportsType(string $subjectType): bool
    {
        return true;
    }

    /**
     * @return array{string, string}|null the claim and the value an attribute requires, or null when the attribute
     *                                    is not one of this voter or is malformed, so that it is abstained on
     */
    private static function getRequiredValue(string $attribute): ?array
    {
        foreach (self::CLAIMS as $prefix => $claim) {
            if (!str_starts_with($attribute, $prefix) || !str_ends_with($attribute, ')')) {
                continue;
            }

            $value = substr($attribute, \strlen($prefix), -1);

            return '' === $value ? null : [$claim, $value];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function getValues(TokenInterface $token, string $claim): array
    {
        if (!$token->hasAttribute(AccessTokenAuthenticator::CLAIMS_ATTRIBUTE)) {
            return [];
        }

        $claims = $token->getAttribute(AccessTokenAuthenticator::CLAIMS_ATTRIBUTE);
        $values = \is_array($claims) ? $claims[$claim] ?? null : null;

        if (\is_string($values)) {
            return [$values];
        }

        if (!\is_array($values) || !array_is_list($values)) {
            return [];
        }

        $strings = [];
        foreach ($values as $value) {
            if (\is_array($value)) {
                $value = $value['value'] ?? null;
            }

            if (\is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }
}
