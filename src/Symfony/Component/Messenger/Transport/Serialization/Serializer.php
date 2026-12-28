<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Transport\Serialization;

use Symfony\Component\Lock\Serializer\LockKeyNormalizer;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Stamp\SerializerStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\ValidationStamp;
use Symfony\Component\Messenger\Transport\Serialization\Normalizer\FlattenExceptionNormalizer;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer as SymfonySerializer;
use Symfony\Component\Serializer\SerializerInterface as SymfonySerializerInterface;
use Symfony\Component\Validator\Constraints\GroupSequence;

/**
 * @author Samuel Roze <samuel.roze@gmail.com>
 */
class Serializer implements SerializerInterface, MessageTypeAwareSerializerInterface
{
    public const MESSENGER_SERIALIZATION_CONTEXT = 'messenger_serialization';
    private const STAMP_HEADER_PREFIX = 'X-Message-Stamp-';

    // these options hold a callable, or let the XML parser resolve external entities
    private const CODE_AFFECTING_CONTEXT_OPTIONS = [
        AbstractNormalizer::CALLBACKS => true,
        AbstractNormalizer::CIRCULAR_REFERENCE_HANDLER => true,
        AbstractObjectNormalizer::MAX_DEPTH_HANDLER => true,
        XmlEncoder::LOAD_OPTIONS => true,
    ];

    private SymfonySerializerInterface $serializer;
    private array $stampContext;
    private static \WeakMap $decoders;

    public function __construct(
        ?SymfonySerializerInterface $serializer = null,
        private string $format = 'json',
        private array $context = [],
    ) {
        $this->serializer = $serializer ?? self::create()->serializer;
        $this->context += [self::MESSENGER_SERIALIZATION_CONTEXT => true];
        // stamps have no serialization metadata, so selecting the attributes of the message would encode them empty
        $this->stampContext = array_diff_key($this->context, array_flip([AbstractNormalizer::ATTRIBUTES, AbstractNormalizer::GROUPS, AbstractNormalizer::IGNORED_ATTRIBUTES]));
    }

    public static function create(): self
    {
        if (!class_exists(SymfonySerializer::class)) {
            throw new LogicException(\sprintf('The "%s" class requires Symfony\'s Serializer component. Try running "composer require symfony/serializer" or use "%s" instead.', __CLASS__, PhpSerializer::class));
        }

        $encoders = [new XmlEncoder(), new JsonEncoder()];
        $normalizers = [
            new FlattenExceptionNormalizer(),
            new DateTimeNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(propertyTypeExtractor: new ReflectionExtractor()),
        ];
        if (class_exists(LockKeyNormalizer::class)) {
            array_unshift($normalizers, new LockKeyNormalizer());
        }

        $serializer = new SymfonySerializer($normalizers, $encoders);

        return new self($serializer);
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        if (!\is_string($encodedEnvelope['body'] ?? null) || '' === $encodedEnvelope['body'] || !($encodedEnvelope['headers'] ?? null)) {
            throw new MessageDecodingFailedException('Encoded envelope should have at least a "body" and some "headers", or maybe you should implement your own serializer.');
        }

        if (!\is_string($encodedEnvelope['headers']['type'] ?? null) || '' === $encodedEnvelope['headers']['type']) {
            throw new MessageDecodingFailedException('Encoded envelope does not have a "type" header.');
        }

        $stamps = $this->decodeStamps($encodedEnvelope);

        $serializerStamp = $this->findLastSerializerStamp($stamps);

        $context = $this->context;
        if (null !== $serializerStamp) {
            $context = $serializerStamp->getContext() + $context;
        }

        try {
            $message = $this->serializer->deserialize($encodedEnvelope['body'], $encodedEnvelope['headers']['type'], $this->format, $context);
        } catch (\Throwable $e) {
            throw new MessageDecodingFailedException('Could not decode message: '.$e->getMessage(), (int) $e->getCode(), $e);
        }

        $stamps[] = $serializedMessageStamp = new SerializedMessageStamp($encodedEnvelope['body']);
        self::$decoders ??= new \WeakMap();
        self::$decoders[$serializedMessageStamp] = [$this, \WeakReference::create($message)];

        return new Envelope($message, $stamps);
    }

    public function getMessageType(array $encodedEnvelope): ?string
    {
        return \is_string($type = $encodedEnvelope['headers']['type'] ?? null) ? $type : null;
    }

    public function encode(Envelope $envelope): array
    {
        $context = $this->context;
        /** @var SerializerStamp|null $serializerStamp */
        if ($serializerStamp = $envelope->last(SerializerStamp::class)) {
            $context = $serializerStamp->getContext() + $context;
        }

        /** @var SerializedMessageStamp|null $serializedMessageStamp */
        $serializedMessageStamp = $envelope->last(SerializedMessageStamp::class);

        // the body can be reused only when it is what this serializer would produce for the decoded message
        if ($serializedMessageStamp && ($decoded = self::$decoders[$serializedMessageStamp] ?? null)) {
            [$decoder, $decodedMessage] = $decoded;

            if ($decodedMessage->get() !== $envelope->getMessage() || [$decoder->serializer, $decoder->format, $decoder->context] !== [$this->serializer, $this->format, $this->context]) {
                $serializedMessageStamp = null;
            }
        }

        $envelope = $envelope->withoutStampsOfType(NonSendableStampInterface::class);

        // handler results are for synchronous callers: retries only need the names of the handlers that already ran
        if ($handledStamps = $envelope->all(HandledStamp::class)) {
            $envelope = $envelope->withoutAll(HandledStamp::class)->with(...\array_map(static fn (HandledStamp $stamp) => new HandledStamp(null, $stamp->getHandlerName()), $handledStamps));
        }

        $headers = ['type' => $envelope->getMessage()::class] + $this->encodeStamps($envelope) + $this->getContentTypeHeader();

        return [
            'body' => $serializedMessageStamp
                ? $serializedMessageStamp->getSerializedMessage()
                : $this->serializer->serialize($envelope->getMessage(), $this->format, $context),
            'headers' => $headers,
        ];
    }

    private function decodeStamps(array $encodedEnvelope): array
    {
        $stamps = [];
        foreach ($encodedEnvelope['headers'] as $name => $value) {
            if (!str_starts_with($name, self::STAMP_HEADER_PREFIX)) {
                continue;
            }

            $class = substr($name, \strlen(self::STAMP_HEADER_PREFIX));

            if (!is_subclass_of($class, StampInterface::class)) {
                throw new MessageDecodingFailedException(\sprintf('Could not decode stamp: "%s" is not a "%s".', $class, StampInterface::class));
            }

            // encoding strips these stamps, so they never come from a transport
            if (is_subclass_of($class, NonSendableStampInterface::class)) {
                continue;
            }

            try {
                if (ValidationStamp::class === $class && XmlEncoder::FORMAT === $this->format && $this->serializer instanceof DecoderInterface && $this->serializer instanceof DenormalizerInterface) {
                    $stamps[] = $this->decodeXmlValidationStamps($value);
                } else {
                    $stamps[] = $this->serializer->deserialize($value, $class.'[]', $this->format, $this->stampContext);
                }
            } catch (\Throwable $e) {
                throw new MessageDecodingFailedException('Could not decode stamp: '.$e->getMessage(), (int) $e->getCode(), $e);
            }
        }
        if ($stamps) {
            $stamps = array_merge(...$stamps);
        }

        foreach ($stamps as $i => $stamp) {
            if ($stamp instanceof SerializerStamp) {
                $stamps[$i] = new SerializerStamp(array_diff_key($stamp->getContext(), self::CODE_AFFECTING_CONTEXT_OPTIONS));
            } elseif ($stamp instanceof ValidationStamp && \is_array($groups = $stamp->getGroups()) && isset($groups['groups']) && class_exists(GroupSequence::class)) {
                // without type information, a GroupSequence decodes as an array
                $stamps[$i] = new ValidationStamp(new GroupSequence((array) $groups['groups']));
            }
        }

        return $stamps;
    }

    /**
     * The XML encoder decodes a list of one group as the group itself, and an empty list as an empty string.
     *
     * @return ValidationStamp[]
     */
    private function decodeXmlValidationStamps(string $value): array
    {
        $stamps = [];
        foreach ((array) $this->serializer->decode($value, $this->format, $this->stampContext) as $data) {
            $stamps[] = \is_string($groups = $data['groups'] ?? null)
                ? new ValidationStamp('' === $groups ? [] : [$groups])
                : $this->serializer->denormalize($data, ValidationStamp::class, $this->format, $this->stampContext);
        }

        return $stamps;
    }

    private function encodeStamps(Envelope $envelope): array
    {
        if (!$allStamps = $envelope->all()) {
            return [];
        }

        $headers = [];
        foreach ($allStamps as $class => $stamps) {
            $headers[self::STAMP_HEADER_PREFIX.$class] = $this->serializer->serialize($stamps, $this->format, $this->stampContext);
        }

        return $headers;
    }

    /**
     * @param StampInterface[] $stamps
     */
    private function findLastSerializerStamp(array $stamps): ?SerializerStamp
    {
        foreach (array_reverse($stamps) as $stamp) {
            if ($stamp instanceof SerializerStamp) {
                return $stamp;
            }
        }

        return null;
    }

    private function getContentTypeHeader(): array
    {
        $mimeType = $this->getMimeTypeForFormat();

        return null === $mimeType ? [] : ['Content-Type' => $mimeType];
    }

    private function getMimeTypeForFormat(): ?string
    {
        return match ($this->format) {
            'json' => 'application/json',
            'xml' => 'application/xml',
            'yml',
            'yaml' => 'application/yaml',
            'csv' => 'text/csv',
            default => null,
        };
    }
}
