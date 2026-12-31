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

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Header\DateHeader;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Part\AbstractMultipartPart;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Normalize Mime message classes.
 *
 * It forces the use of a PropertyNormalizer instance for normalization
 * of all data objects composing a Message.
 *
 * Emails using resources for any parts are not serializable.
 */
final class MimeMessageNormalizer implements NormalizerInterface, DenormalizerInterface, SerializerAwareInterface
{
    private const CONTENT_ATTRIBUTES = ['text', 'html', 'body', 'message'];

    private NormalizerInterface&DenormalizerInterface $serializer;
    private array $headerClassMap;
    private \ReflectionProperty $headersProperty;

    public function __construct(private readonly PropertyNormalizer $normalizer)
    {
        $this->headerClassMap = (new \ReflectionClassConstant(Headers::class, 'HEADER_CLASS_MAP'))->getValue();
        $this->headersProperty = new \ReflectionProperty(Headers::class, 'headers');
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            RawMessage::class => true,
            Headers::class => true,
            HeaderInterface::class => true,
            Address::class => true,
            AbstractPart::class => false, // depends on the "class" key of the data
        ];
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        if (!$serializer instanceof NormalizerInterface || !$serializer instanceof DenormalizerInterface) {
            throw new LogicException(\sprintf('The passed serializer should implement both NormalizerInterface and DenormalizerInterface, "%s" given.', get_debug_type($serializer)));
        }
        $this->serializer = $serializer;
        $this->normalizer->setSerializer($serializer);
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if ($data instanceof Headers) {
            $ret = [];
            foreach ($this->headersProperty->getValue($data) as $name => $header) {
                $ret[$name] = $this->serializer->normalize($header, $format, $context);
            }

            return $ret;
        }

        $ret = $this->normalizer->normalize($data, $format, $context);

        if ($data instanceof AbstractPart) {
            $ret['class'] = $data::class;
            unset($ret['seekable'], $ret['handle']);

            if (!isset($ret['cid'])) {
                unset($ret['cid']);
            }
        }

        if ($data instanceof HeaderInterface && $data::class !== $this->getHeaderClass($data->getName())) {
            $ret['class'] = $data::class;
        }

        if ($data instanceof RawMessage) {
            $ret['class'] = $data::class;

            if (\array_key_exists('message', $ret) && null === $ret['message']) {
                unset($ret['message']);
            }
        }

        // contents that aren't valid UTF-8 can't be encoded to JSON
        foreach (self::CONTENT_ATTRIBUTES as $attribute) {
            if (\is_string($ret[$attribute] ?? null) && !preg_match('//u', $ret[$attribute])) {
                $ret[$attribute] = ['base64' => base64_encode($ret[$attribute])];
            }
        }

        return $ret;
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        if (Headers::class === $type) {
            $ret = [];
            foreach ($data as $headers) {
                foreach ($headers as $header) {
                    $class = isset($header['class']) ? $this->resolveClass($header, HeaderInterface::class, $context) : $this->getHeaderClass($header['name']);
                    unset($header['class']);

                    if (is_a($class, DateHeader::class, true) && isset($header['dateTime'])) {
                        $header['date'] = $header['dateTime'];
                    }

                    $ret[] = $this->serializer->denormalize($header, $class, $format, $context);
                }
            }

            return new Headers(...$ret);
        }

        if (\is_array($data)) {
            foreach (self::CONTENT_ATTRIBUTES as $attribute) {
                if (\is_string($data[$attribute]['base64'] ?? null)) {
                    $data[$attribute] = base64_decode($data[$attribute]['base64']);
                }
            }
        }

        if (is_a($type, AbstractPart::class, true)) {
            $type = $this->resolveClass($data, $type, $context);
            unset($data['class']);
            $data['headers'] = $this->serializer->denormalize($data['headers'], Headers::class, $format, $context);

            foreach (['name', 'disposition'] as $attribute) {
                if (!isset($data[$attribute])) {
                    unset($data[$attribute]);
                }
            }

            // constructors don't take the properties as arguments, e.g. DataPart splits its content type into a media type and a subtype
            $part = (new \ReflectionClass($type))->newInstanceWithoutConstructor();

            // the types of these private properties cannot be read from the child classes
            if ($part instanceof AbstractMultipartPart) {
                $parts = array_map(fn ($part) => $this->serializer->denormalize($part, AbstractPart::class, $format, $context), $data['parts'] ?? []);
                (new \ReflectionProperty(AbstractMultipartPart::class, 'parts'))->setValue($part, $parts);
                unset($data['parts']);
            } elseif ($part instanceof TextPart && \is_array($data['body'] ?? null)) {
                $path = $data['body']['path'] ?? null;
                $filename = $data['body']['filename'] ?? null;

                if (!\is_string($path) || (null !== $filename && !\is_string($filename))) {
                    throw NotNormalizableValueException::createForUnexpectedDataType('The body of a part must be a string, or an array with a "path" string and an optional "filename" string.', $data['body'], ['string', 'array'], $context['deserialization_path'] ?? null);
                }

                // the serializer doesn't create File objects
                (new \ReflectionProperty(TextPart::class, 'body'))->setValue($part, new File($path, $filename));
                unset($data['body']);
            }

            $context[AbstractNormalizer::OBJECT_TO_POPULATE] = $part;
        } elseif (RawMessage::class === $type && !\is_array($data)) {
            // a raw message is a string, an iterable of strings or a resource
            return new RawMessage($data);
        } elseif (\is_array($data) && is_a($type, RawMessage::class, true)) {
            if (RawMessage::class === $type && \array_key_exists('class', $data)) {
                $type = $this->resolveClass($data, RawMessage::class, $context);
            }

            unset($data['class']);
        }

        return $this->normalizer->denormalize($data, $type, $format, $context);
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof RawMessage || $data instanceof Headers || $data instanceof HeaderInterface || $data instanceof Address || $data instanceof AbstractPart;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return is_a($type, RawMessage::class, true) || Headers::class === $type || AbstractPart::class === $type
            || (\is_array($data) && isset($data['class']) && is_a($type, AbstractPart::class, true));
    }

    private function getHeaderClass(string $name): string
    {
        $class = $this->headerClassMap[strtolower($name)] ?? UnstructuredHeader::class;

        return \is_array($class) ? $class[0] : $class;
    }

    private function resolveClass(mixed $data, string $baseClass, array $context): string
    {
        $class = $data['class'] ?? null;

        if (!\is_string($class) || !is_a($class, $baseClass, true)) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('Expected a subclass of "%s", got "%s".', $baseClass, \is_string($class) ? $class : get_debug_type($class)), $data, [$baseClass], $context['deserialization_path'] ?? null);
        }

        return $class;
    }
}
