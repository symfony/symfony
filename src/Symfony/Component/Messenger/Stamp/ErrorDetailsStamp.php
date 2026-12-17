<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Stamp;

use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;

/**
 * Stamp applied when a messages fails due to an exception in the handler.
 */
final class ErrorDetailsStamp implements StampInterface
{
    public function __construct(
        private readonly string $exceptionClass,
        private readonly int|string $exceptionCode,
        private readonly string $exceptionMessage,
        private readonly ?FlattenException $flattenException = null,
    ) {
    }

    public static function create(\Throwable $throwable): self
    {
        if ($throwable instanceof HandlerFailedException) {
            $throwable = $throwable->getPrevious();
        }

        $flattenException = null;
        if (!$throwable instanceof RecoverableExceptionInterface && class_exists(FlattenException::class)) {
            $flattenException = FlattenException::createFromThrowable($throwable);
            $flattenException->setTrace([], $throwable->getFile(), $throwable->getLine());
            $flattenException->setMessage(self::replaceInvalidUtf8($flattenException->getMessage()));
            foreach ($flattenException->getAllPrevious() as $previous) {
                $previous->setTrace([], $previous->getFile(), $previous->getLine());
                $previous->setMessage(self::replaceInvalidUtf8($previous->getMessage()));
            }
        }

        return new self($throwable::class, $throwable->getCode(), self::replaceInvalidUtf8($throwable->getMessage()), $flattenException);
    }

    public function getExceptionClass(): string
    {
        return $this->exceptionClass;
    }

    public function getExceptionCode(): int|string
    {
        return $this->exceptionCode;
    }

    public function getExceptionMessage(): string
    {
        return $this->exceptionMessage;
    }

    public function getFlattenException(): ?FlattenException
    {
        return $this->flattenException;
    }

    public function equals(?self $that): bool
    {
        if (null === $that) {
            return false;
        }

        // compare codes as strings: XML does not preserve their type
        if ($this->flattenException && $that->flattenException) {
            return $this->flattenException->getClass() === $that->flattenException->getClass()
                && (string) $this->flattenException->getCode() === (string) $that->flattenException->getCode()
                && $this->flattenException->getFile() === $that->flattenException->getFile()
                && $this->flattenException->getLine() === $that->flattenException->getLine();
        }

        return $this->exceptionClass === $that->exceptionClass
            && (string) $this->exceptionCode === (string) $that->exceptionCode
            && $this->exceptionMessage === $that->exceptionMessage;
    }

    /**
     * Exception messages can hold any bytes, but not all formats can encode them.
     */
    private static function replaceInvalidUtf8(string $message): string
    {
        return preg_match('//u', $message) ? $message : json_decode(json_encode($message, \JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
