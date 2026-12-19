<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Marshaller;

use Symfony\Component\Cache\Exception\InvalidArgumentException;

/**
 * Signs values with HMAC-SHA256, bound to their key, and verifies them before they are unmarshalled.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class SigningMarshaller implements MarshallerInterface
{
    private \Closure|array|null $signingKeys;
    private MarshallerInterface $marshaller;

    /**
     * @param string|non-empty-list<string|null>|(\Closure():(string|non-empty-list<string|null>|null)) $signingKey A key of at least 32 bytes, a list of keys where the first key signs and all keys verify (null meaning no signature), or a closure that returns them or null to not sign
     */
    public function __construct(
        #[\SensitiveParameter] \Closure|string|array $signingKey,
        ?MarshallerInterface $marshaller = null,
    ) {
        $this->signingKeys = $signingKey instanceof \Closure ? $signingKey : self::checkSigningKeys($signingKey);
        $this->marshaller = $marshaller ?? new DefaultMarshaller();
    }

    public function marshall(array $values, ?array &$failed): array
    {
        $values = $this->marshaller->marshall($values, $failed);

        if (null !== $signingKey = $this->getSigningKeys()[0] ?? null) {
            foreach ($values as $id => $value) {
                $values[$id] .= self::sign($value, $id, $signingKey);
            }
        }

        return $values;
    }

    /**
     * @param string|null $key
     */
    public function unmarshall(string $value/* , ?string $key = null */): mixed
    {
        $key = 1 < \func_num_args() ? func_get_arg(1) : null;

        // an empty value carries no payload and tells session handlers that no session exists
        if ('' !== $value && null !== $signingKeys = $this->getSigningKeys()) {
            $value = self::verify($value, (string) $key, $signingKeys);
        }

        return $this->marshaller->unmarshall($value, $key);
    }

    private function getSigningKeys(): ?array
    {
        if ($this->signingKeys instanceof \Closure) {
            $signingKeys = ($this->signingKeys)();
            $this->signingKeys = null !== $signingKeys ? self::checkSigningKeys($signingKeys) : null;
        }

        return $this->signingKeys;
    }

    private static function checkSigningKeys(#[\SensitiveParameter] string|array $signingKeys): array
    {
        if (!$signingKeys = \is_array($signingKeys) ? array_values($signingKeys) : [$signingKeys]) {
            throw new InvalidArgumentException('At least one signing key is required.');
        }
        foreach ($signingKeys as $signingKey) {
            if (null !== $signingKey && 32 > \strlen($signingKey)) {
                throw new InvalidArgumentException('The signing key must be at least 32 bytes long.');
            }
        }

        return $signingKeys;
    }

    private static function sign(string $payload, string $key, #[\SensitiveParameter] string $signingKey): string
    {
        // the length prefix keeps the boundary between the key and the payload unambiguous
        return hash_hmac('sha256', pack('N', \strlen($key)).$key.$payload, $signingKey, true);
    }

    /**
     * Returns the payload of a signed value, so that values that were not signed for this key never reach the decorated marshaller.
     */
    private static function verify(string $value, string $key, #[\SensitiveParameter] array $signingKeys): string
    {
        if (32 < \strlen($value)) {
            $payload = substr($value, 0, -32);
            $signature = substr($value, -32);

            foreach ($signingKeys as $signingKey) {
                if (null !== $signingKey && hash_equals(self::sign($payload, $key, $signingKey), $signature)) {
                    return $payload;
                }
            }
        }

        if (\in_array(null, $signingKeys, true)) {
            return $value;
        }

        throw new \DomainException('Failed to verify the signature of the value.');
    }
}
