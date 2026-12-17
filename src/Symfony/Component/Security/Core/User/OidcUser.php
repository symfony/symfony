<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\User;

use function Symfony\Component\String\u;

/**
 * UserInterface implementation used by the security workflows with an OIDC server:
 * the "oidc_login" authenticator and the access-token OIDC handlers.
 */
class OidcUser implements UserInterface
{
    private array $additionalClaims = [];

    public function __construct(
        private readonly ?string $userIdentifier = null,
        private readonly array $roles = ['ROLE_USER'],

        // Standard Claims (https://openid.net/specs/openid-connect-core-1_0.html#StandardClaims)
        private readonly ?string $sub = null,
        private ?string $name = null,
        private readonly ?string $givenName = null,
        private readonly ?string $familyName = null,
        private readonly ?string $middleName = null,
        private readonly ?string $nickname = null,
        private readonly ?string $preferredUsername = null,
        private readonly ?string $profile = null,
        private readonly ?string $picture = null,
        private readonly ?string $website = null,
        private readonly ?string $email = null,
        private readonly ?bool $emailVerified = null,
        private readonly ?string $gender = null,
        private readonly ?string $birthdate = null,
        private readonly ?string $zoneinfo = null,
        private readonly ?string $locale = null,
        private readonly ?string $phoneNumber = null,
        private readonly ?bool $phoneNumberVerified = null,
        private readonly ?array $address = null,
        private readonly ?\DateTimeInterface $updatedAt = null,

        // Additional Claims (https://openid.net/specs/openid-connect-core-1_0.html#AdditionalClaims)
        ...$additionalClaims,
    ) {
        if (null === $sub || '' === $sub) {
            throw new \InvalidArgumentException('The "sub" claim cannot be empty.');
        }

        $this->additionalClaims = $additionalClaims['additionalClaims'] ?? $additionalClaims;
    }

    /**
     * Builds a user from the claims returned by an OIDC provider.
     *
     * Claim names are camel-cased onto the constructor arguments, and the ones matching
     * no argument become additional claims. Every claim is mapped this way, so a "roles"
     * claim does grant the roles it holds: only pass claims you decided to trust, either
     * because you verified where they come from or because you mapped them yourself.
     * Claims whose value does not match the type of their constructor argument are ignored,
     * so that a misbehaving provider cannot break authentication with a TypeError.
     *
     * @param array<string, mixed> $claims
     */
    public static function fromClaims(array $claims): static
    {
        if (!\function_exists('Symfony\Component\String\u')) {
            throw new \LogicException(\sprintf('You cannot use "%s()" since the String component is not installed. Try running "composer require symfony/string".', __METHOD__));
        }

        foreach ($claims as $claim => $value) {
            unset($claims[$claim]);
            if ('' === $value || null === $value) {
                continue;
            }
            $claim = u($claim)->camel()->toString();

            // drop the claims whose value cannot fit their typed constructor argument:
            // a TypeError would escape the authentication flow as a 500 response
            $fits = match ($claim) {
                'roles', 'address', 'additionalClaims' => \is_array($value),
                'emailVerified', 'phoneNumberVerified' => \is_scalar($value),
                'updatedAt' => is_numeric($value),
                'userIdentifier', 'sub', 'name', 'givenName', 'familyName', 'middleName', 'nickname', 'preferredUsername', 'profile', 'picture', 'website', 'email', 'gender', 'birthdate', 'zoneinfo', 'locale', 'phoneNumber' => \is_scalar($value) || $value instanceof \Stringable,
                default => true,
            };

            if ($fits) {
                $claims[$claim] = $value;
            }
        }

        if (isset($claims['updatedAt'])) {
            $claims['updatedAt'] = \DateTimeImmutable::createFromTimestamp((int) $claims['updatedAt']);
        }

        // a string "false" would cast to true, so only a recognizable boolean is kept,
        // and any other value is dropped rather than turned into a verified flag
        foreach (['emailVerified', 'phoneNumberVerified'] as $flag) {
            if (isset($claims[$flag]) && null === $claims[$flag] = filter_var($claims[$flag], \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)) {
                unset($claims[$flag]);
            }
        }

        // a subclass that changes the constructor signature breaks this factory anyway,
        // and late static binding is what lets it keep its own type here
        // @phpstan-ignore new.static
        return new static(...$claims);
    }

    /**
     * OIDC or OAuth specs don't have any "role" notion.
     *
     * If you want to implement "roles" from your OIDC server,
     * send a "roles" constructor argument to this object
     * (e.g.: using a custom UserProvider).
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getUserIdentifier(): string
    {
        return (string) ($this->userIdentifier ?? $this->getSub());
    }

    public function getSub(): ?string
    {
        return $this->sub;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getGivenName(): ?string
    {
        return $this->givenName;
    }

    public function getFamilyName(): ?string
    {
        return $this->familyName;
    }

    public function getMiddleName(): ?string
    {
        return $this->middleName;
    }

    public function getNickname(): ?string
    {
        return $this->nickname;
    }

    public function getPreferredUsername(): ?string
    {
        return $this->preferredUsername;
    }

    public function getProfile(): ?string
    {
        return $this->profile;
    }

    public function getPicture(): ?string
    {
        return $this->picture;
    }

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getEmailVerified(): ?bool
    {
        return $this->emailVerified;
    }

    public function getGender(): ?string
    {
        return $this->gender;
    }

    public function getBirthdate(): ?string
    {
        return $this->birthdate;
    }

    public function getZoneinfo(): ?string
    {
        return $this->zoneinfo;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function getPhoneNumber(): ?string
    {
        return $this->phoneNumber;
    }

    public function getphoneNumberVerified(): ?bool
    {
        return $this->phoneNumberVerified;
    }

    public function getAddress(): ?array
    {
        return $this->address;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getAdditionalClaims(): array
    {
        return $this->additionalClaims;
    }
}
