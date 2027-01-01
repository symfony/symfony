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

/**
 * Serializes/unserializes values using phpser if available, serialize() otherwise, or igbinary_serialize() when requested.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class DefaultMarshaller implements MarshallerInterface
{
    private bool $useIgbinarySerialize = false;
    private bool $usePhpSerSerialize = false;
    private bool $throwOnSerializationFailure = false;

    /**
     * @param bool|null $useIgbinarySerialize True to use igbinary, false to force native PHP serialization, null to use phpser when available
     *
     * @stable-parameter-names
     */
    public function __construct(?bool $useIgbinarySerialize = null, bool $throwOnSerializationFailure = false)
    {
        if ($useIgbinarySerialize && (!\extension_loaded('igbinary') || version_compare('3.1.6', phpversion('igbinary'), '>'))) {
            throw new CacheException(\extension_loaded('igbinary') ? 'Please upgrade the "igbinary" PHP extension to v3.1.6 or higher.' : 'The "igbinary" PHP extension is not loaded.');
        }
        $this->useIgbinarySerialize = true === $useIgbinarySerialize;
        // checked here and not when compiling the container, which can happen where phpser is not loaded
        $this->usePhpSerSerialize = null === $useIgbinarySerialize && self::isPhpSerLoaded();
        $this->throwOnSerializationFailure = $throwOnSerializationFailure;
    }

    public function marshall(array $values, ?array &$failed): array
    {
        $serialized = $failed = [];

        foreach ($values as $id => $value) {
            try {
                if ($this->useIgbinarySerialize) {
                    $serialized[$id] = igbinary_serialize($value);
                } elseif ($this->usePhpSerSerialize) {
                    $serialized[$id] = phpser_serialize($value);
                } else {
                    $serialized[$id] = serialize($value);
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

    public function unmarshall(string $value): mixed
    {
        if ('b:0;' === $value) {
            return false;
        }
        if ('N;' === $value) {
            return null;
        }
        if ('b:1;' === $value) {
            return true;
        }
        static $igbinaryNull;
        if ($value === $igbinaryNull ??= \extension_loaded('igbinary') ? igbinary_serialize(null) : false) {
            return null;
        }
        $unserializeCallbackHandler = ini_set('unserialize_callback_func', __CLASS__.'::handleUnserializeCallback');
        try {
            // phpser values start with a version byte, native ones with a letter and igbinary ones with \x00
            if ('' !== $value && "\x00" < $value[0] && "\x20" > $value[0]) {
                if (!self::isPhpSerLoaded()) {
                    throw new \RuntimeException(\extension_loaded('phpser') ? 'Please upgrade the "phpser" PHP extension to v0.10.3 or higher.' : 'Failed to unserialize values, did you forget to install the "phpser" extension?');
                }
                static $phpserNull;
                if ($value === ($phpserNull ??= phpser_serialize(null))) {
                    return null;
                }
                if (null !== $value = phpser_unserialize($value)) {
                    return $value;
                }

                throw new \DomainException('Failed to unserialize phpser value.');
            } elseif (':' === ($value[1] ?? ':')) {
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

    /**
     * phpser calls unserialize_callback_func for missing classes since v0.10.3, which makes handleUnserializeCallback() turn them into cache misses.
     */
    private static function isPhpSerLoaded(): bool
    {
        return \extension_loaded('phpser') && version_compare(phpversion('phpser'), '0.10.3', '>=');
    }
}
