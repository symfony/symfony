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

/**
 * Stands for an uploaded file in the data of a request payload until a property typed for files gets it.
 *
 * It isn't a file, can't be cast to a string and keeps the file private.
 * This way, other properties can't use the path of the temporary file.
 *
 * @internal
 */
final class UploadedFileReference
{
    public function __construct(
        private readonly UploadedFile $file,
    ) {
    }
}
