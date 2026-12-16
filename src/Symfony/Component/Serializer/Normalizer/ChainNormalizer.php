<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Normalizer;

use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Holds a collection of normalizers and selects the first one supporting the given data.
 *
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class ChainNormalizer implements NormalizerInterface, NormalizerAwareInterface, SerializerAwareInterface
{
    /**
     * @var array<string, array<string, array<string, array<bool>>>>
     */
    private static array $sharedNormalizerCache = [];

    /**
     * @var array<string, array<string, array<bool>>>
     */
    private array $normalizerCache = [];

    private readonly ?string $sharedCacheKey;

    /**
     * @param NormalizerInterface[] $normalizers
     * @param array<string, mixed>  $defaultContext
     */
    public function __construct(
        private readonly array $normalizers = [],
        private readonly array $defaultContext = [],
        ?string $sharedCacheKey = null,
    ) {
        $this->sharedCacheKey = null === $sharedCacheKey ? null : $sharedCacheKey.':'.hash('xxh128', serialize(array_map(get_class(...), $normalizers)));

        foreach ($normalizers as $normalizer) {
            if ($normalizer instanceof NormalizerAwareInterface) {
                $normalizer->setNormalizer($this);
            }
        }
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if ($normalizer = $this->getNormalizer($data, $format, $context)) {
            return $normalizer->normalize($data, $format, $context);
        }

        if (null === $data || \is_scalar($data)) {
            return $data;
        }

        if (\is_array($data) && !$data && ($context[Serializer::EMPTY_ARRAY_AS_OBJECT] ?? $this->defaultContext[Serializer::EMPTY_ARRAY_AS_OBJECT] ?? false)) {
            return new \ArrayObject();
        }

        if (is_iterable($data)) {
            if ($data instanceof \Countable && ($context[AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS] ?? $this->defaultContext[AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS] ?? false) && !\count($data)) {
                return new \ArrayObject();
            }

            $normalized = [];
            foreach ($data as $key => $val) {
                if (\is_scalar($val) && [] === ($this->normalizerCache[$format ?? '']['native-'.\gettype($val)] ?? null)) {
                    $normalized[$key] = $val;
                } else {
                    $normalized[$key] = $this->normalize($val, $format, $context);
                }
            }

            return $normalized;
        }

        if (\is_object($data)) {
            throw new NotNormalizableValueException(\sprintf('Could not normalize object of type "%s", no supporting normalizer found.', get_debug_type($data)));
        }

        throw new NotNormalizableValueException('An unexpected value could not be normalized: '.(!\is_resource($data) ? var_export($data, true) : \sprintf('"%s" resource', get_resource_type($data))));
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return null !== $this->getNormalizer($data, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    public function setNormalizer(NormalizerInterface $normalizer): void
    {
        foreach ($this->normalizers as $child) {
            if ($child instanceof NormalizerAwareInterface) {
                $child->setNormalizer($normalizer);
            }
        }
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        foreach ($this->normalizers as $child) {
            if ($child instanceof SerializerAwareInterface) {
                $child->setSerializer($serializer);
            }
        }
    }

    /**
     * Returns a matching normalizer.
     *
     * @param mixed       $data    Data to get the serializer for
     * @param string|null $format  Format name, present to give the option to normalizers to act differently based on formats
     * @param array       $context Options available to the normalizer
     */
    private function getNormalizer(mixed $data, ?string $format, array $context): ?NormalizerInterface
    {
        if (\is_object($data)) {
            $type = $data::class;
            $genericType = 'object';
        } else {
            $type = 'native-'.\gettype($data);
            $genericType = '*';
        }

        if (!isset($this->normalizerCache[$format ?? ''][$type])) {
            if (null !== $this->sharedCacheKey && isset(self::$sharedNormalizerCache[$this->sharedCacheKey][$format ?? ''][$type])) {
                $this->normalizerCache[$format ?? ''][$type] = self::$sharedNormalizerCache[$this->sharedCacheKey][$format ?? ''][$type];
            } else {
                $this->normalizerCache[$format ?? ''][$type] = [];

                foreach ($this->normalizers as $k => $normalizer) {
                    $supportedTypes = $normalizer->getSupportedTypes($format);

                    foreach ($supportedTypes as $supportedType => $isCacheable) {
                        if (\in_array($supportedType, ['*', 'object'], true)
                            || $type !== $supportedType && ('object' !== $genericType || !is_subclass_of($type, $supportedType))
                        ) {
                            continue;
                        }

                        if (null === $isCacheable) {
                            unset($supportedTypes['*'], $supportedTypes['object']);
                        } elseif ($this->normalizerCache[$format ?? ''][$type][$k] = $isCacheable && $normalizer->supportsNormalization($data, $format, $context)) {
                            break 2;
                        }

                        break;
                    }

                    if (null === $isCacheable = $supportedTypes[\array_key_exists($genericType, $supportedTypes) ? $genericType : '*'] ?? null) {
                        continue;
                    }

                    if ($this->normalizerCache[$format ?? ''][$type][$k] ??= $isCacheable && $normalizer->supportsNormalization($data, $format, $context)) {
                        break;
                    }
                }

                if (null !== $this->sharedCacheKey) {
                    self::$sharedNormalizerCache[$this->sharedCacheKey][$format ?? ''][$type] = $this->normalizerCache[$format ?? ''][$type];
                }
            }
        }

        foreach ($this->normalizerCache[$format ?? ''][$type] as $k => $cached) {
            $normalizer = $this->normalizers[$k];
            if ($cached || $normalizer->supportsNormalization($data, $format, $context)) {
                return $normalizer;
            }
        }

        return null;
    }
}
