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

use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

/**
 * Normalizes an object implementing the {@see \DateTimeInterface} to a date string.
 * Denormalizes a date string to an instance of {@see \DateTime} or {@see \DateTimeImmutable}.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
final class DateTimeNormalizer implements NormalizerInterface, DenormalizerInterface
{
    public const FORMAT_KEY = 'datetime_format';
    public const TIMEZONE_KEY = 'datetime_timezone';
    public const CAST_KEY = 'datetime_cast';
    public const FORCE_TIMEZONE_KEY = 'datetime_force_timezone';

    private array $defaultContext = [
        self::FORMAT_KEY => \DateTimeInterface::RFC3339,
        self::TIMEZONE_KEY => null,
        self::CAST_KEY => null,
        self::FORCE_TIMEZONE_KEY => false,
    ];

    private const SUPPORTED_TYPES = [
        \DateTimeInterface::class => true,
        \DateTimeImmutable::class => true,
        \DateTime::class => true,
    ];

    public function __construct(array $defaultContext = [])
    {
        $this->setDefaultContext($defaultContext);
    }

    public function setDefaultContext(array $defaultContext): void
    {
        $this->defaultContext = array_merge($this->defaultContext, $defaultContext);
    }

    public function getSupportedTypes(?string $format): array
    {
        return self::SUPPORTED_TYPES;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): int|float|string
    {
        if (!$data instanceof \DateTimeInterface) {
            throw new InvalidArgumentException('The object must implement the "\DateTimeInterface".');
        }

        $dateTimeFormat = $context[self::FORMAT_KEY] ?? $this->defaultContext[self::FORMAT_KEY];
        $timezone = $this->getTimezone($context);

        if (null !== $timezone) {
            $data = clone $data;
            $data = $data->setTimezone($timezone);
        }

        $cast = $context[self::CAST_KEY] ?? $this->defaultContext[self::CAST_KEY];
        $value = $data->format($dateTimeFormat);

        // Before the epoch, negative whole seconds and positive fractions must be added.
        if ('float' === $cast && ('U.u' === $dateTimeFormat || 'U.v' === $dateTimeFormat) && '-' === $value[0]) {
            [$seconds, $fraction] = explode('.', $value);

            return round((float) $seconds + (float) ('0.'.$fraction), \strlen($fraction));
        }

        return match ($cast) {
            'int' => (int) $value,
            'float' => (float) $value,
            default => $value,
        };
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof \DateTimeInterface;
    }

    /**
     * @throws NotNormalizableValueException
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): \DateTimeInterface
    {
        $dateTimeFormat = $context[self::FORMAT_KEY] ?? $this->defaultContext[self::FORMAT_KEY] ?? null;

        // Encoders like CSV and XML return the numbers written with the "float" cast as strings
        if (\is_string($data) && ('U.u' === $dateTimeFormat || 'U.v' === $dateTimeFormat) && 'float' === ($context[self::CAST_KEY] ?? $this->defaultContext[self::CAST_KEY]) && is_numeric($data)) {
            $data = (float) $data;
        }

        if (\is_int($data) || \is_float($data)) {
            switch ($dateTimeFormat) {
                case 'U':
                    $data = \sprintf('%d', $data);
                    break;
                case 'U.u':
                case 'U.v':
                    $digits = 'U.u' === $dateTimeFormat ? 6 : 3;
                    $data = \sprintf('%.'.$digits.'F', $data);
                    // PHP reads "-1.250000" as -1 + 0.25, so -1.25 must be written "-2.750000".
                    if ('-' === $data[0] && is_numeric($data) && str_repeat('0', $digits) !== $fraction = substr($data, -$digits)) {
                        $data = \sprintf('%.0F.%0'.$digits.'d', (float) substr($data, 0, -$digits - 1) - 1, 10 ** $digits - (int) $fraction);
                    }
                    break;
            }
        }

        if (!\is_string($data) || '' === trim($data)) {
            throw NotNormalizableValueException::createForUnexpectedDataType('The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.', $data, ['string'], $context['deserialization_path'] ?? null, true);
        }

        try {
            if (\DateTimeInterface::class === $type) {
                $type = \DateTimeImmutable::class;
            }

            $timezone = $this->getTimezone($context);
            $dateTimeFormat = $context[self::FORMAT_KEY] ?? null;

            if (null !== $dateTimeFormat) {
                if (false !== $object = $type::createFromFormat($dateTimeFormat, $data, $timezone)) {
                    $this->rejectNonexistentDate($type::getLastErrors(), $data, $dateTimeFormat, $context);

                    return $this->enforceTimezone($object, $context);
                }

                $dateTimeErrors = $type::getLastErrors();

                throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Parsing datetime string "%s" using format "%s" resulted in %d errors: ', $data, $dateTimeFormat, $dateTimeErrors['error_count'])."\n".implode("\n", $this->formatDateTimeErrors($dateTimeErrors['errors'])), $data, ['string'], $context['deserialization_path'] ?? null, true);
            }

            $defaultDateTimeFormat = $this->defaultContext[self::FORMAT_KEY] ?? null;

            if (null !== $defaultDateTimeFormat) {
                try {
                    if (false !== $object = $type::createFromFormat($defaultDateTimeFormat, $data, $timezone)) {
                        $this->rejectNonexistentDate($type::getLastErrors(), $data, $defaultDateTimeFormat, $context);

                        return $this->enforceTimezone($object, $context);
                    }
                } catch (NotNormalizableValueException $e) {
                    throw $e;
                } catch (\Exception) {
                }
            }

            $dateTimeObject = new $type($data, $timezone);
            // the constructor of $type can parse another date, which resets getLastErrors()
            $result = date_parse($data);
            // PHP gives the same warning for ordinal dates, e.g. "2020-060", but reads them correctly
            if (31 >= $result['day']) {
                $this->rejectNonexistentDate($result, $data, null, $context);
            }

            if (null !== $defaultDateTimeFormat && !\array_key_exists(self::FORMAT_KEY, $context)) {
                trigger_deprecation('symfony/serializer', '8.1', 'Parsing date "%s" for type "%s" using the loose constructor is deprecated and will throw a "%s" in 9.0 when it does not match the default format "%s". Either fix the input to match the format, or pass "%s" => null in the denormalization context to opt in to the loose parser explicitly.', $data, $type, NotNormalizableValueException::class, $defaultDateTimeFormat, self::FORMAT_KEY);
            }

            return $this->enforceTimezone($dateTimeObject, $context);
        } catch (NotNormalizableValueException $e) {
            throw $e;
        } catch (\Exception|\ValueError $e) {
            throw NotNormalizableValueException::createForUnexpectedDataType($e->getMessage(), $data, ['string'], $context['deserialization_path'] ?? null, false, $e->getCode(), $e);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return is_a($type, \DateTimeInterface::class, true);
    }

    /**
     * Rejects dates that PHP moves to the next month with only a warning, e.g. February 30th.
     *
     * Other warnings, e.g. for leap seconds or for the trailing data allowed by the "+" format modifier, do not make the input invalid.
     *
     * @throws NotNormalizableValueException
     */
    private function rejectNonexistentDate(array|false $result, string $data, ?string $dateTimeFormat, array $context): void
    {
        if (!$warnings = array_filter($result['warnings'] ?? [], static fn (string $warning) => 'The parsed date was invalid' === $warning)) {
            return;
        }

        throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Parsing datetime string "%s"%s resulted in %d warnings: ', $data, null === $dateTimeFormat ? '' : \sprintf(' using format "%s"', $dateTimeFormat), \count($warnings))."\n".implode("\n", $this->formatDateTimeErrors($warnings)), $data, ['string'], $context['deserialization_path'] ?? null, true);
    }

    /**
     * Formats datetime errors.
     *
     * @return string[]
     */
    private function formatDateTimeErrors(array $errors): array
    {
        $formattedErrors = [];

        foreach ($errors as $pos => $message) {
            $formattedErrors[] = \sprintf('at position %d: %s', $pos, $message);
        }

        return $formattedErrors;
    }

    private function getTimezone(array $context): ?\DateTimeZone
    {
        $dateTimeZone = $context[self::TIMEZONE_KEY] ?? $this->defaultContext[self::TIMEZONE_KEY];

        if (null === $dateTimeZone) {
            return null;
        }

        return $dateTimeZone instanceof \DateTimeZone ? $dateTimeZone : new \DateTimeZone($dateTimeZone);
    }

    private function enforceTimezone(\DateTime|\DateTimeImmutable $object, array $context): \DateTimeInterface
    {
        $timezone = $this->getTimezone($context);
        $forceTimezone = $context[self::FORCE_TIMEZONE_KEY] ?? $this->defaultContext[self::FORCE_TIMEZONE_KEY];

        if (null === $timezone || !$forceTimezone) {
            return $object;
        }

        return $object->setTimezone($timezone);
    }
}
