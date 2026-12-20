<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Part;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class FileTest extends TestCase
{
    public function testSerializerDoesNotCreateFileFromData()
    {
        $serializer = new Serializer([new ObjectNormalizer()]);

        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('Data expected to be an instance of "%s" ("array" given).', File::class));

        $serializer->denormalize(['path' => __FILE__, 'filename' => 'file.txt'], File::class);
    }
}
