<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\NameConverter;

use Symfony\Component\Serializer\Exception\UnexpectedPropertyException;

/**
 * Underscore to camelCase name converter.
 *
 * @author Kévin Dunglas <kevin@dunglas.dev>
 */
final class SnakeCaseToCamelCaseNameConverter implements NameConverterInterface
{
    /**
     * Require all properties to be written in camelCase.
     */
    public const REQUIRE_CAMEL_CASE_PROPERTIES = 'require_camel_case_properties';

    /**
     * @var array<string, string>
     */
    private array $normalizeCache = [];

    /**
     * @var array<string, string>
     */
    private array $denormalizeCache = [];

    /**
     * @param string[]|null $attributes     The list of attributes to rename or null for all attributes
     * @param bool          $lowerCamelCase Use lowerCamelCase style
     */
    public function __construct(
        private readonly ?array $attributes = null,
        private readonly bool $lowerCamelCase = true,
    ) {
    }

    /**
     * @param class-string|null    $class
     * @param array<string, mixed> $context
     */
    public function normalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
    {
        if (isset($this->normalizeCache[$propertyName])) {
            return $this->normalizeCache[$propertyName];
        }

        if (null !== $this->attributes && !\in_array($propertyName, $this->attributes, true)) {
            $camelCasedName = $propertyName;
        } else {
            // (*SKIP) resumes after a run of separators that nothing follows, instead of scanning it again from each separator
            $camelCasedName = preg_replace_callback('/(^|_|\.)++(*SKIP)(.)/', static fn ($match) => ('.' === $match[1] ? '_' : '').strtoupper($match[2]), $propertyName) ?? $propertyName;

            if ($this->lowerCamelCase) {
                $camelCasedName = lcfirst($camelCasedName);
            }
        }

        // Avoid retaining arbitrarily long keys from the input.
        if (256 < \strlen($propertyName)) {
            return $camelCasedName;
        }

        if (1000 < \count($this->normalizeCache)) {
            $this->normalizeCache = \array_slice($this->normalizeCache, 500, null, true);
        }

        return $this->normalizeCache[$propertyName] = $camelCasedName;
    }

    /**
     * @param class-string|null    $class
     * @param array<string, mixed> $context
     */
    public function denormalize(string $propertyName, ?string $class = null, ?string $format = null, array $context = []): string
    {
        if (($context[self::REQUIRE_CAMEL_CASE_PROPERTIES] ?? false) && $propertyName !== $this->normalize($propertyName, $class, $format, $context)) {
            throw new UnexpectedPropertyException($propertyName);
        }

        if (isset($this->denormalizeCache[$propertyName])) {
            return $this->denormalizeCache[$propertyName];
        }

        $snakeCased = strtolower(preg_replace('/[A-Z]/', '_\\0', lcfirst($propertyName)));
        if (null !== $this->attributes && !\in_array($snakeCased, $this->attributes, true)) {
            $snakeCased = $propertyName;
        }

        // Avoid retaining arbitrarily long keys from the input.
        if (256 < \strlen($propertyName)) {
            return $snakeCased;
        }

        if (1000 < \count($this->denormalizeCache)) {
            $this->denormalizeCache = \array_slice($this->denormalizeCache, 500, null, true);
        }

        return $this->denormalizeCache[$propertyName] = $snakeCased;
    }
}
