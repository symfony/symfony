<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Transformer;

use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * Transforms a {@see \DateTimeInterface} to a string and vice versa.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @psalm-type Options = array{
 *     date_time_format?: string,
 *     date_time_timezone?: string|\DateTimeZone,
 *     ...<string, mixed>,
 * }
 *
 * @implements ValueObjectTransformerInterface<\DateTimeInterface, string>
 */
final class DateTimeValueObjectTransformer implements ValueObjectTransformerInterface
{
    public const FORMAT_KEY = 'date_time_format';
    public const TIMEZONE_KEY = 'date_time_timezone';

    /**
     * @param Options $options
     */
    public function transform(object $object, array $options = []): string
    {
        if (!$object instanceof \DateTimeInterface) {
            throw new InvalidArgumentException('The native value must implement the "\DateTimeInterface".');
        }

        $timezone = $this->getTimezone($options);
        if ($timezone && method_exists($object, 'setTimezone')) {
            $object = (clone $object)->setTimezone($timezone);
        }

        return $object->format($options[self::FORMAT_KEY] ?? \DateTimeInterface::RFC3339);
    }

    /**
     * @param Options $options
     */
    public function reverseTransform(int|float|string|bool|null $scalar, array $options = []): \DateTimeImmutable
    {
        if (!\is_string($scalar) || '' === trim($scalar)) {
            throw new InvalidArgumentException('The JSON value is either not an string, or an empty string; you should pass a string that can be parsed with the passed format or a valid DateTime string.');
        }

        $dateTimeFormat = $options[self::FORMAT_KEY] ?? null;
        $timezone = $this->getTimezone($options);

        if (null !== $dateTimeFormat) {
            if (str_contains($scalar, "\0")) {
                throw new InvalidArgumentException(\sprintf('Parsing datetime string "%s" using format "%s" failed: null bytes are not allowed.', $scalar, $dateTimeFormat));
            }

            if ($dateTime = \DateTimeImmutable::createFromFormat($dateTimeFormat, $scalar, $timezone)) {
                if (\in_array('The parsed date was invalid', \DateTimeImmutable::getLastErrors()['warnings'] ?? [], true)) {
                    throw new InvalidArgumentException(\sprintf('Parsing datetime string "%s" using format "%s" failed: the date does not exist.', $scalar, $dateTimeFormat));
                }

                return $dateTime;
            }

            $dateTimeErrors = \DateTimeImmutable::getLastErrors();

            throw new InvalidArgumentException(\sprintf('Parsing datetime string "%s" using format "%s" resulted in %d errors: ', $scalar, $dateTimeFormat, $dateTimeErrors['error_count'])."\n".implode("\n", $this->formatDateTimeErrors($dateTimeErrors['errors'])));
        }

        try {
            $dateTime = new \DateTimeImmutable($scalar, $timezone);
        } catch (\Throwable) {
            $dateTimeErrors = \DateTimeImmutable::getLastErrors();

            throw new InvalidArgumentException(\sprintf('Parsing datetime string "%s" resulted in %d errors: ', $scalar, $dateTimeErrors['error_count'])."\n".implode("\n", $this->formatDateTimeErrors($dateTimeErrors['errors'])));
        }

        if (\in_array('The parsed date was invalid', \DateTimeImmutable::getLastErrors()['warnings'] ?? [], true)) {
            $parsed = date_parse($scalar);

            if (false !== $parsed['year'] && $parsed['day'] <= 31) {
                throw new InvalidArgumentException(\sprintf('Parsing datetime string "%s" failed: the date does not exist.', $scalar));
            }
        }

        return $dateTime;
    }

    /**
     * @return BuiltinType<TypeIdentifier::STRING>
     */
    public static function getStreamValueType(): BuiltinType
    {
        return Type::string();
    }

    public static function getValueObjectClassName(): string
    {
        return \DateTimeInterface::class;
    }

    /**
     * @param Options $options
     */
    private function getTimezone(array $options): ?\DateTimeZone
    {
        if (!($dateTimeZone = $options[self::TIMEZONE_KEY] ?? null)) {
            return null;
        }

        if ($dateTimeZone instanceof \DateTimeZone) {
            return $dateTimeZone;
        }

        try {
            return new \DateTimeZone($dateTimeZone);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException(\sprintf('The "%s" option must be a valid timezone, "%s" given.', self::TIMEZONE_KEY, \is_string($dateTimeZone) ? $dateTimeZone : get_debug_type($dateTimeZone)), 0, $e);
        }
    }

    /**
     * @param array<int, string> $errors
     *
     * @return list<string>
     */
    private function formatDateTimeErrors(array $errors): array
    {
        $formattedErrors = [];

        foreach ($errors as $pos => $message) {
            $formattedErrors[] = \sprintf('at position %d: %s', $pos, $message);
        }

        return $formattedErrors;
    }
}
