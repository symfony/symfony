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

use Psr\Clock\ClockInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Security\Core\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Signature\Exception\ExpiredSignatureException;
use Symfony\Component\Security\Core\Signature\Exception\InvalidSignatureException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Creates and validates secure hashes used in login links, remember-me cookies and reset password tokens.
 *
 * @author Wouter de Jong <wouter@wouterj.nl>
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
class SignatureHasher
{
    private array $secrets;

    /**
     * @param array                         $signatureProperties      Properties of the User; the hash is invalidated if these properties change
     * @param string|non-empty-list<string> $secret                   The secret, or a list of secrets to rotate it: the first one signs, all of them verify
     * @param ExpiredSignatureStorage|null  $expiredSignaturesStorage If provided, secures a sequence of hashes that are expired
     * @param int|null                      $maxUses                  Used together with $expiredSignatureStorage to allow a maximum usage of a hash
     * @param string                        $purpose                  What the hashes are used for, e.g. "login_link"; hashes made for another purpose are rejected
     */
    public function __construct(
        private PropertyAccessorInterface $propertyAccessor,
        private array $signatureProperties,
        #[\SensitiveParameter] string|array $secret,
        private ?ExpiredSignatureStorage $expiredSignaturesStorage = null,
        private ?int $maxUses = null,
        private ?ClockInterface $clock = null,
        string $purpose = '',
    ) {
        $this->secrets = \is_array($secret) ? array_values($secret) : [$secret];

        if (!$this->secrets || \in_array('', $this->secrets, true)) {
            throw new InvalidArgumentException('A non-empty secret is required.');
        }

        if ('' !== $purpose) {
            $this->secrets = array_map(static fn ($secret) => hash_hmac('sha256', $purpose, $secret, true), $this->secrets);
        }
    }

    /**
     * Verifies the hash using the provided user identifier and expire time.
     *
     * This method must be called before the user object is loaded from a provider.
     *
     * @param int                               $expires    The expiry time as a unix timestamp
     * @param string                            $hash       The plaintext hash provided by the request
     * @param array<string, \Stringable|scalar> $parameters Extra values covered by the signature
     *
     * @throws InvalidSignatureException If the signature does not match the provided parameters
     * @throws ExpiredSignatureException If the signature is no longer valid
     */
    public function acceptSignatureHash(string $userIdentifier, int $expires, string $hash/* , array $parameters = [] */): void
    {
        $parameters = 3 < \func_num_args() ? func_get_arg(3) : [];

        if ($expires < ($this->clock?->now()->getTimestamp() ?? time())) {
            throw new ExpiredSignatureException('Signature has expired.');
        }

        if (!$this->hasValidHmac($hash, $expires, $userIdentifier, $parameters)) {
            throw new InvalidSignatureException('Invalid or expired signature.');
        }
    }

    /**
     * Verifies the hash using the provided user and expire time.
     *
     * @param int                               $expires    The expiry time as a unix timestamp
     * @param string                            $hash       The plaintext hash provided by the request
     * @param array<string, \Stringable|scalar> $parameters Extra values covered by the signature
     *
     * @throws InvalidSignatureException If the signature does not match the provided parameters
     * @throws ExpiredSignatureException If the signature is no longer valid
     */
    public function verifySignatureHash(UserInterface $user, int $expires, string $hash/* , array $parameters = [] */): void
    {
        $parameters = 3 < \func_num_args() ? func_get_arg(3) : [];

        if ($expires < $now = ($this->clock?->now()->getTimestamp() ?? time())) {
            throw new ExpiredSignatureException('Signature has expired.');
        }

        $fieldsHash = substr($hash, 44);

        // hashes made before the second half was keyed with the secret stay valid until they expire
        if (!array_any([...$this->secrets, null], fn ($secret) => hash_equals($this->computeFieldsHash($user, $parameters, $secret), $fieldsHash)) || !$this->hasValidHmac($hash, $expires, $user->getUserIdentifier(), $parameters)) {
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
     * @param int                               $expires    The expiry time as a unix timestamp
     * @param array<string, \Stringable|scalar> $parameters Extra values covered by the signature
     */
    public function computeSignatureHash(UserInterface $user, int $expires/* , array $parameters = [] */): string
    {
        $parameters = 2 < \func_num_args() ? func_get_arg(2) : [];
        $fieldsHash = $this->computeFieldsHash($user, $parameters, $this->secrets[0]);

        return $this->generateHash($this->secrets[0], $fieldsHash.self::squashParameters($parameters).':'.$expires.':'.$user->getUserIdentifier()).$fieldsHash;
    }

    /**
     * Hashes the signature properties and the extra parameters, the second half of the hash.
     *
     * Without a secret, it computes the unkeyed hash of older versions.
     */
    private function computeFieldsHash(UserInterface $user, array $parameters, #[\SensitiveParameter] ?string $secret): string
    {
        $fields = '';

        foreach ($this->signatureProperties as $property) {
            $value = $this->propertyAccessor->getValue($user, $property) ?? '';
            if ($value instanceof \UnitEnum) {
                $value = serialize($value);
            } else {
                if ($value instanceof \DateTimeInterface) {
                    $value = $value->format('c');
                } elseif (!\is_scalar($value) && !$value instanceof \Stringable) {
                    throw new \InvalidArgumentException(\sprintf('The property path "%s" on the user object "%s" must return a value that can be cast to a string, but "%s" was returned.', $property, $user::class, get_debug_type($value)));
                }
                $value = base64_encode($value);
            }
            $fields .= ':'.$value;
        }

        $fields .= self::squashParameters($parameters);

        return strtr(base64_encode(null !== $secret ? hash_hmac('sha256', $fields, $secret, true) : hash('sha256', $fields, true)), '+/=', '-_~');
    }

    private function hasValidHmac(string $hash, int $expires, string $userIdentifier, array $parameters): bool
    {
        // the expiry time and the identifier must not be able to move into the second half of the hash
        if (88 !== \strlen($hash)) {
            return false;
        }

        $hmac = substr($hash, 0, 44);
        // the parameters come before the identifier, so that no identifier can be read as parameters
        $payload = substr($hash, 44).self::squashParameters($parameters).':'.$expires.':'.$userIdentifier;

        return array_any($this->secrets, fn ($secret) => hash_equals($this->generateHash($secret, $payload), $hmac));
    }

    /**
     * Renders extra parameters as a single string that can take part in the signature.
     *
     * @param array<string, \Stringable|scalar> $parameters
     */
    private static function squashParameters(array $parameters): string
    {
        if (!$parameters) {
            return '';
        }

        ksort($parameters);

        $result = '';

        foreach ($parameters as $key => $value) {
            if (!\is_scalar($value) && !$value instanceof \Stringable) {
                throw new \InvalidArgumentException(\sprintf('Login link parameter "%s" must be a scalar or a stringable object, "%s" given.', $key, get_debug_type($value)));
            }

            // booleans travel in the query string as "0" and "1", sign them the same way
            $result .= ':'.base64_encode($key).'_'.base64_encode(\is_bool($value) ? (string) (int) $value : (string) $value);
        }

        return $result;
    }

    private function generateHash(#[\SensitiveParameter] string $secret, string $tokenValue): string
    {
        return strtr(base64_encode(hash_hmac('sha256', $tokenValue, $secret, true)), '+/=', '-_~');
    }
}
