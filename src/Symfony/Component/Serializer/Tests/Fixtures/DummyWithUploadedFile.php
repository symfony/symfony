<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Fixtures;

use Symfony\Component\HttpFoundation\File\UploadedFile;

class DummyWithUploadedFile
{
    public $file;

    public function __construct(?UploadedFile $file = null)
    {
        $this->file = $file;
    }
}
