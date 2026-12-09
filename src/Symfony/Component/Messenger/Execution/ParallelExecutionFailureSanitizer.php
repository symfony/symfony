<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Execution;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;

/**
 * @internal
 */
final class ParallelExecutionFailureSanitizer
{
    public static function decorateFailedEnvelope(Envelope $envelope): Envelope
    {
        return $envelope
            ->withoutStampsOfType(AckStamp::class)
            ->withoutStampsOfType(NoAutoAckStamp::class);
    }

    public static function sanitizeError(\Throwable $error, Envelope $envelope): \Throwable
    {
        if ($error instanceof HandlerFailedException) {
            return new HandlerFailedException($envelope, self::sanitizeWrappedExceptions($error->getWrappedExceptions(), $envelope));
        }

        if ($error instanceof DelayedMessageHandlingException) {
            return new DelayedMessageHandlingException(self::sanitizeWrappedExceptions($error->getWrappedExceptions(), $envelope), $envelope);
        }

        if ($error instanceof ValidationFailedException) {
            $error = new ValidationFailedException($error->getViolatingMessage(), $error->getViolations(), $envelope);
        }

        $previous = $error->getPrevious();
        $sanitizedPrevious = null === $previous ? null : self::sanitizeError($previous, $envelope);

        // unserialize() drops a $code that is not an integer (e.g. the SQLSTATE string of a \PDOException) and
        // getCode() then fails in the consuming process: such an error cannot be sent as is, even if serialize() works
        if (\is_int($error->getCode())) {
            // keep the error and its class, only replace the part of its chain that cannot be sent
            $relink = $sanitizedPrevious !== $previous;
            if ($relink) {
                self::setPrevious($error, $sanitizedPrevious);
            }

            try {
                serialize($error);

                return $error;
            } catch (\Throwable) {
                if ($relink) {
                    self::setPrevious($error, $previous);
                }
            }
        }

        return match (true) {
            $error instanceof RecoverableExceptionInterface => new RecoverableMessageHandlingException($error->getMessage(), (int) $error->getCode(), $sanitizedPrevious, $error->getRetryDelay(), !method_exists($error, 'forceRetry') || $error->forceRetry()),
            $error instanceof UnrecoverableExceptionInterface => new UnrecoverableMessageHandlingException($error->getMessage(), (int) $error->getCode(), $sanitizedPrevious),
            default => new RuntimeException($error->getMessage(), (int) $error->getCode(), $sanitizedPrevious),
        };
    }

    private static function setPrevious(\Throwable $error, ?\Throwable $previous): void
    {
        (new \ReflectionProperty($error instanceof \Exception ? \Exception::class : \Error::class, 'previous'))->setValue($error, $previous);
    }

    private static function sanitizeWrappedExceptions(array $exceptions, Envelope $envelope): array
    {
        foreach ($exceptions as $key => $exception) {
            $exceptions[$key] = self::sanitizeError($exception, $envelope);
        }

        return $exceptions;
    }
}
