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

use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\ValidationFailedException as MessageValidationFailedException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerAwareTrait;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Normalizes errors according to the Problem Details for HTTP APIs spec (RFC 9457).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9457
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Yonel Ceruto <yonelceruto@gmail.com>
 */
class ProblemNormalizer implements NormalizerInterface, SerializerAwareInterface
{
    use SerializerAwareTrait;

    public const TITLE = 'title';
    public const TYPE = 'type';
    public const STATUS = 'status';

    public function __construct(
        private readonly bool $debug = false,
        private array $defaultContext = [],
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            FlattenException::class => __CLASS__ === self::class,
        ];
    }

    public function normalize(mixed $object, ?string $format = null, array $context = []): array
    {
        if (!$object instanceof FlattenException) {
            throw new InvalidArgumentException(\sprintf('The object must implement "%s".', FlattenException::class));
        }

        $error = [];
        $context += $this->defaultContext;
        $debug = $this->debug && ($context['debug'] ?? true);
        $exception = $context['exception'] ?? null;
        if ($exception instanceof HttpExceptionInterface) {
            $exception = $exception->getPrevious();

            if ($exception instanceof PartialDenormalizationException) {
                $trans = $this->translator ? $this->translator->trans(...) : static fn ($m, $p) => strtr($m, $p);
                $template = 'This value should be of type {{ type }}.';
                $violations = array_map(
                    static fn ($e) => [
                        'propertyPath' => $e->getPath(),
                        'title' => $trans($template, [
                            '{{ type }}' => implode('|', $e->getExpectedTypes() ?? ['?']),
                        ], 'validators'),
                        'template' => $template,
                        'parameters' => [
                            '{{ type }}' => implode('|', $e->getExpectedTypes() ?? ['?']),
                        ],
                    ] + ($debug || $e->canUseMessageForUser() ? ['hint' => $e->getMessage()] : []),
                    $exception->getNotNormalizableValueErrors()
                );
                if (null !== $extraAttributesError = $exception->getExtraAttributesError()) {
                    $extraTemplate = 'This attribute was not expected.';
                    foreach ($extraAttributesError->getExtraAttributes() as $extraAttribute) {
                        $violations[] = [
                            'propertyPath' => $extraAttribute,
                            'title' => $trans($extraTemplate, [], 'validators'),
                            'template' => $extraTemplate,
                            'parameters' => [],
                        ];
                    }
                }
                $error = [
                    self::TYPE => 'https://symfony.com/errors/validation',
                    self::TITLE => 'Validation Failed',
                    'violations' => $violations,
                ];
                $error['detail'] = implode("\n", array_map(static fn ($e) => $e['propertyPath'].': '.$e['title'], $error['violations']));
            } elseif (($exception instanceof ValidationFailedException || $exception instanceof MessageValidationFailedException)
                && $this->serializer instanceof NormalizerInterface
                && $this->serializer->supportsNormalization($exception->getViolations(), $format, $context)
            ) {
                $error = $this->serializer->normalize($exception->getViolations(), $format, $context);
            }
        }

        $type = $error[self::TYPE] ?? $context[self::TYPE] ?? 'https://tools.ietf.org/html/rfc2616#section-10';
        $status = $context[self::STATUS] ?? $object->getStatusCode();
        $error = [
            self::TYPE => $type,
            self::TITLE => $error[self::TITLE] ?? $context[self::TITLE] ?? ('about:blank' === $type ? self::getStatusPhrase($status) : null) ?? 'An error occurred',
            self::STATUS => $status,
            'detail' => $error['detail'] ?? ($debug ? $object->getMessage() : $object->getStatusText()),
        ] + $error;
        if ($debug) {
            $error['class'] = $object->getClass();
            $error['trace'] = $object->getTrace();
        }

        return $error;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof FlattenException;
    }

    /**
     * With the "about:blank" type, RFC 9457 (section 4.2.1) expects the title to be the status code's phrase.
     */
    private static function getStatusPhrase(mixed $statusCode): ?string
    {
        if (!\is_int($statusCode) || !class_exists(Response::class)) {
            return null;
        }

        return Response::$statusTexts[$statusCode] ?? null;
    }
}
