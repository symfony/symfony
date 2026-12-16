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

use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Holds a collection of denormalizers and selects the first one supporting the given data.
 *
 * @author Tobias Nyholm <tobias.nyholm@gmail.com>
 */
final class ChainDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface, SerializerAwareInterface
{
    private const SCALAR_TYPES = [
        'int' => true,
        'bool' => true,
        'float' => true,
        'string' => true,
    ];

    /**
     * @var array<string, array<string, array<string, array<bool>>>>
     */
    private static array $sharedDenormalizerCache = [];

    /**
     * @var array<string, array<string, array<bool>>>
     */
    private array $denormalizerCache = [];

    private readonly ?string $sharedCacheKey;

    /**
     * @param DenormalizerInterface[] $denormalizers
     * @param array<string, mixed>    $defaultContext
     */
    public function __construct(
        private readonly array $denormalizers = [],
        private readonly array $defaultContext = [],
        ?string $sharedCacheKey = null,
    ) {
        $this->sharedCacheKey = null === $sharedCacheKey ? null : $sharedCacheKey.':'.hash('xxh128', serialize(array_map(get_class(...), $denormalizers)));

        foreach ($denormalizers as $denormalizer) {
            if ($denormalizer instanceof DenormalizerAwareInterface) {
                $denormalizer->setDenormalizer($this);
            }
        }
    }

    /**
     * @throws NotNormalizableValueException
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        if (isset($context[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS], $context['not_normalizable_value_exceptions'])) {
            throw new LogicException('Passing a value for "not_normalizable_value_exceptions" context key is not allowed.');
        }

        if (isset($context[DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS], $context['extra_attributes_exceptions'])) {
            throw new LogicException('Passing a value for "extra_attributes_exceptions" context key is not allowed.');
        }

        $denormalizer = $this->getDenormalizer($data, $type, $format, $context);

        // Check for a denormalizer first, e.g. the data is wrapped
        if (!$denormalizer && isset(self::SCALAR_TYPES[$type])) {
            if (!('is_'.$type)($data)) {
                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Data expected to be of type "%s" ("%s" given).', $type, get_debug_type($data)), $data, [$type], $context['deserialization_path'] ?? null, true);
            }

            return $data;
        }

        if (!$denormalizer) {
            throw new NotNormalizableValueException(\sprintf('Could not denormalize object of type "%s", no supporting normalizer found.', $type));
        }

        $collectNotNormalizable = ($context[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS] ?? $this->defaultContext[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS] ?? false) && !isset($context['not_normalizable_value_exceptions']);
        $collectExtraAttributes = ($context[DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS] ?? $this->defaultContext[DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS] ?? false) && !isset($context['extra_attributes_exceptions']);

        /** @var NotNormalizableValueException[] $notNormalizableErrors */
        $notNormalizableErrors = [];
        /** @var ExtraAttributesException[] $extraAttributesExceptions */
        $extraAttributesExceptions = [];

        if ($collectNotNormalizable) {
            unset($context[DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS]);
            $context['not_normalizable_value_exceptions'] = &$notNormalizableErrors;
        }

        if ($collectExtraAttributes) {
            unset($context[DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS]);
            $context['extra_attributes_exceptions'] = &$extraAttributesExceptions;
        }

        if ($collectNotNormalizable || $collectExtraAttributes) {
            $context['_max_collected_denormalization_errors'] ??= 50;
        }

        $denormalized = $denormalizer->denormalize($data, $type, $format, $context);

        if ($notNormalizableErrors || $extraAttributesExceptions) {
            // merge errors so that one path has only one error
            $uniqueErrors = [];
            foreach ($notNormalizableErrors as $error) {
                if (null === $error->getPath()) {
                    $uniqueErrors[] = $error;
                    continue;
                }

                $uniqueErrors[$error->getPath()] ??= $error;
            }

            throw new PartialDenormalizationException($denormalized, array_values($uniqueErrors), $extraAttributesExceptions);
        }

        return $denormalized;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return isset(self::SCALAR_TYPES[$type]) || null !== $this->getDenormalizer($data, $type, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    public function setDenormalizer(DenormalizerInterface $denormalizer): void
    {
        foreach ($this->denormalizers as $child) {
            if ($child instanceof DenormalizerAwareInterface) {
                $child->setDenormalizer($denormalizer);
            }
        }
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        foreach ($this->denormalizers as $child) {
            if ($child instanceof SerializerAwareInterface) {
                $child->setSerializer($serializer);
            }
        }
    }

    /**
     * Returns a matching denormalizer.
     *
     * @param mixed       $data    Data to restore
     * @param string      $class   The expected class to instantiate or type to convert to
     * @param string|null $format  Format name, present to give the option to normalizers to act differently based on formats
     * @param array       $context Options available to the denormalizer
     */
    private function getDenormalizer(mixed $data, string $class, ?string $format, array $context): ?DenormalizerInterface
    {
        if (!isset($this->denormalizerCache[$format ?? ''][$class])) {
            if (null !== $this->sharedCacheKey && isset(self::$sharedDenormalizerCache[$this->sharedCacheKey][$format ?? ''][$class])) {
                $this->denormalizerCache[$format ?? ''][$class] = self::$sharedDenormalizerCache[$this->sharedCacheKey][$format ?? ''][$class];
            } else {
                $this->denormalizerCache[$format ?? ''][$class] = [];
                $genericType = class_exists($class) || interface_exists($class, false) ? 'object' : '*';

                foreach ($this->denormalizers as $k => $denormalizer) {
                    $supportedTypes = $denormalizer->getSupportedTypes($format);
                    $doesClassRepresentCollection = str_ends_with($class, '[]');

                    foreach ($supportedTypes as $supportedType => $isCacheable) {
                        if (\in_array($supportedType, ['*', 'object'], true)
                            || $class !== $supportedType && ('object' !== $genericType || !is_a($class, $supportedType, true))
                            && !($doesClassRepresentCollection && str_ends_with($supportedType, '[]') && is_subclass_of(strstr($class, '[]', true), strstr($supportedType, '[]', true)))
                        ) {
                            continue;
                        }

                        if (null === $isCacheable) {
                            unset($supportedTypes['*'], $supportedTypes['object']);
                        } elseif ($this->denormalizerCache[$format ?? ''][$class][$k] = $isCacheable && $denormalizer->supportsDenormalization(null, $class, $format, $context)) {
                            break 2;
                        }

                        break;
                    }

                    if (null === $isCacheable = $supportedTypes[\array_key_exists($genericType, $supportedTypes) ? $genericType : '*'] ?? null) {
                        continue;
                    }

                    if ($this->denormalizerCache[$format ?? ''][$class][$k] ??= $isCacheable && $denormalizer->supportsDenormalization(null, $class, $format, $context)) {
                        break;
                    }
                }

                if (null !== $this->sharedCacheKey) {
                    self::$sharedDenormalizerCache[$this->sharedCacheKey][$format ?? ''][$class] = $this->denormalizerCache[$format ?? ''][$class];
                }
            }
        }

        foreach ($this->denormalizerCache[$format ?? ''][$class] as $k => $cached) {
            $denormalizer = $this->denormalizers[$k];
            if ($cached || $denormalizer->supportsDenormalization($data, $class, $format, $context)) {
                return $denormalizer;
            }
        }

        return null;
    }
}
