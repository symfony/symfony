<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Signature;

use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Creates and validates secure hashes used in login links and remember-me cookies.
 *
 * @author Wouter de Jong <wouter@wouterj.nl>
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
class SignatureHasher
{
    private PropertyAccessorInterface $propertyAccessor;
    private array $signatureProperties;
    private string $secret;
    private ?ExpiredSignatureStorage $expiredSignaturesStorage;
    private ?int $maxUses;

    /**
     * @param array                        $signatureProperties      Properties of the User; the hash is invalidated if these properties change
     * @param ExpiredSignatureStorage|null $expiredSignaturesStorage If provided, secures a sequence of hashes that are expired
     * @param int|null                     $maxUses                  Used together with $expiredSignatureStorage to allow a maximum usage of a hash
     * @param string                       $purpose                  What the hashes are used for, e.g. "login_link"; hashes made for another purpose are rejected
     */
    public function __construct(PropertyAccessorInterface $propertyAccessor, array $signatureProperties, #[\SensitiveParameter] string $secret, ?ExpiredSignatureStorage $expiredSignaturesStorage = null, ?int $maxUses = null, string $purpose = '')
    {
        if (!$secret) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        $this->propertyAccessor = $propertyAccessor;
        $this->signatureProperties = $signatureProperties;
        $this->secret = '' === $purpose ? $secret : hash_hmac('sha256', $purpose, $secret, true);
        $this->expiredSignaturesStorage = $expiredSignaturesStorage;
        $this->maxUses = $maxUses;
    }

    /**
     * Verifies the hash using the provided user identifier and expire time.
     *
     * This method must be called before the user object is loaded from a provider.
     *
     * @param int    $expires The expiry time as a unix timestamp
     * @param string $hash    The plaintext hash provided by the request
     *
     * @throws InvalidSignatureException If the signature does not match the provided parameters
     * @throws ExpiredSignatureException If the signature is no longer valid
     */
    public function acceptSignatureHash(string $userIdentifier, int $expires, string $hash): void
    {
        if ($expires < time()) {
            throw new ExpiredSignatureException('Signature has expired.');
        }

        if (!$this->hasValidHmac($hash, $expires, $userIdentifier)) {
            throw new InvalidSignatureException('Invalid or expired signature.');
        }
    }

    /**
     * Verifies the hash using the provided user and expire time.
     *
     * @param int    $expires The expiry time as a unix timestamp
     * @param string $hash    The plaintext hash provided by the request
     *
     * @throws InvalidSignatureException If the signature does not match the provided parameters
     * @throws ExpiredSignatureException If the signature is no longer valid
     */
    public function verifySignatureHash(UserInterface $user, int $expires, string $hash): void
    {
        if ($expires < $now = time()) {
            throw new ExpiredSignatureException('Signature has expired.');
        }

        $fieldsHash = substr($hash, 44);

        // hashes made before the second half was keyed with the secret stay valid until they expire
        if ((!hash_equals($this->computeFieldsHash($user, true), $fieldsHash) && !hash_equals($this->computeFieldsHash($user, false), $fieldsHash)) || !$this->hasValidHmac($hash, $expires, $user->getUserIdentifier())) {
            throw new InvalidSignatureException('Invalid or expired signature.');
        }

        // the usages are counted until the signature expires, including the second of its expiry time
        if ($this->expiredSignaturesStorage && $this->maxUses && $this->expiredSignaturesStorage->incrementUsages($hash, $expires - $now + 1) > $this->maxUses) {
            throw new ExpiredSignatureException(\sprintf('Signature can only be used "%d" times.', $this->maxUses));
        }
    }

    /**
     * Computes the secure hash for the provided user and expire time.
     *
     * @param int $expires The expiry time as a unix timestamp
     */
    public function computeSignatureHash(UserInterface $user, int $expires): string
    {
        $fieldsHash = $this->computeFieldsHash($user, true);

        return $this->generateHash($fieldsHash.':'.$expires.':'.$user->getUserIdentifier()).$fieldsHash;
    }

    private function generateHash(string $tokenValue): string
    {
        return strtr(base64_encode(hash_hmac('sha256', $tokenValue, $this->secret, true)), '+/=', '-_~');
    }

    private function computeFieldsHash(UserInterface $user, bool $keyed): string
    {
        $fields = '';

        foreach ($this->signatureProperties as $property) {
            $value = $this->propertyAccessor->getValue($user, $property) ?? '';
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('c');
            }

            if (!\is_scalar($value) && !$value instanceof \Stringable) {
                throw new \InvalidArgumentException(\sprintf('The property path "%s" on the user object "%s" must return a value that can be cast to a string, but "%s" was returned.', $property, $user::class, get_debug_type($value)));
            }
            $fields .= ':'.base64_encode($value);
        }

        return strtr(base64_encode($keyed ? hash_hmac('sha256', $fields, $this->secret, true) : hash('sha256', $fields, true)), '+/=', '-_~');
    }

    private function hasValidHmac(string $hash, int $expires, string $userIdentifier): bool
    {
        // the expiry time and the identifier must not be able to move into the second half of the hash
        return 88 === \strlen($hash) && hash_equals(substr($hash, 0, 44), $this->generateHash(substr($hash, 44).':'.$expires.':'.$userIdentifier));
    }
}
