<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Gives the uploaded files of a request payload to the properties and parameters typed for files.
 */
final class UploadedFileDenormalizer implements DenormalizerInterface
{
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): UploadedFile
    {
        $file = (fn () => $this->file)->call($data);

        if (!$file instanceof $type) {
            throw NotNormalizableValueException::createForUnexpectedDataType(\sprintf('An uploaded file cannot be denormalized to "%s".', $type), $file, [$type], $context['deserialization_path'] ?? null);
        }

        return $file;
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return $data instanceof UploadedFileReference && is_a($type, \SplFileInfo::class, true);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [\SplFileInfo::class => false];
    }
}
