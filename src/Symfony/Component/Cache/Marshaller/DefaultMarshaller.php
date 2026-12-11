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

use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException;

/**
 * Serializes/unserializes values using igbinary_serialize() if available, serialize() otherwise.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class DefaultMarshaller implements MarshallerInterface
{
    private bool $useIgbinarySerialize = false;
    private bool $throwOnSerializationFailure = false;
    private \Closure|array|null $signingKeys;

    /**
     * @param string|non-empty-list<string|null>|(\Closure():(string|non-empty-list<string|null>|null))|null $signingKey A key of at least 32 bytes to sign values with HMAC-SHA256, a list of keys where the first key signs and all keys verify (null meaning no signature), or a closure that returns them or null to not sign
     */
    public function __construct(?bool $useIgbinarySerialize = null, bool $throwOnSerializationFailure = false, #[\SensitiveParameter] \Closure|string|array|null $signingKey = null)
    {
        if ($useIgbinarySerialize && (!\extension_loaded('igbinary') || version_compare('3.1.6', phpversion('igbinary'), '>'))) {
            throw new CacheException(\extension_loaded('igbinary') ? 'Please upgrade the "igbinary" PHP extension to v3.1.6 or higher.' : 'The "igbinary" PHP extension is not loaded.');
        }
        $this->useIgbinarySerialize = true === $useIgbinarySerialize;
        $this->throwOnSerializationFailure = $throwOnSerializationFailure;
        $this->signingKeys = null === $signingKey || $signingKey instanceof \Closure ? $signingKey : self::checkSigningKeys($signingKey);
    }

    public function marshall(array $values, ?array &$failed): array
    {
        $serialized = $failed = [];
        $signingKey = $this->getSigningKeys()[0] ?? null;

        foreach ($values as $id => $value) {
            try {
                if ($this->useIgbinarySerialize) {
                    $serialized[$id] = igbinary_serialize($value);
                } else {
                    $serialized[$id] = serialize($value);
                }
                if (null !== $signingKey) {
                    $serialized[$id] .= self::sign($serialized[$id], $id, $signingKey);
                }
            } catch (\Exception $e) {
                if ($this->throwOnSerializationFailure) {
                    throw new \ValueError($e->getMessage(), 0, $e);
                }
                $failed[] = $id;
            }
        }

        return $serialized;
    }

    /**
     * @param string|null $key
     */
    public function unmarshall(string $value/* , ?string $key = null */): mixed
    {
        if (null !== $signingKeys = $this->getSigningKeys()) {
            $value = self::verify($value, 1 < \func_num_args() ? (string) func_get_arg(1) : '', $signingKeys);
        }
        if ('b:0;' === $value) {
            return false;
        }
        if ('N;' === $value) {
            return null;
        }
        static $igbinaryNull;
        if ($value === $igbinaryNull ??= \extension_loaded('igbinary') ? igbinary_serialize(null) : false) {
            return null;
        }
        $unserializeCallbackHandler = ini_set('unserialize_callback_func', __CLASS__.'::handleUnserializeCallback');
        try {
            if (':' === ($value[1] ?? ':')) {
                if (false !== $value = unserialize($value, ['allowed_classes' => true])) {
                    return $value;
                }
            } elseif (false === $igbinaryNull) {
                throw new \RuntimeException('Failed to unserialize values, did you forget to install the "igbinary" extension?');
            } elseif (null !== $value = igbinary_unserialize($value)) {
                return $value;
            }

            throw new \DomainException(error_get_last() ? error_get_last()['message'] : 'Failed to unserialize values.');
        } catch (\Error $e) {
            throw new \ErrorException($e->getMessage(), $e->getCode(), \E_ERROR, $e->getFile(), $e->getLine());
        } finally {
            ini_set('unserialize_callback_func', $unserializeCallbackHandler);
        }
    }

    /**
     * @internal
     */
    public static function handleUnserializeCallback(string $class): never
    {
        throw new \DomainException('Class not found: '.$class);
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
     * Returns the payload of a signed value, so that values that were not signed for this key are never unserialized.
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
