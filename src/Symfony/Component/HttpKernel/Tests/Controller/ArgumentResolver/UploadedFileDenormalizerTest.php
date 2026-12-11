<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\Controller\ArgumentResolver;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UploadedFileDenormalizer;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UploadedFileReference;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

class UploadedFileDenormalizerTest extends TestCase
{
    #[TestWith([UploadedFile::class])]
    #[TestWith([File::class])]
    #[TestWith([\SplFileInfo::class])]
    public function testDenormalizeForTypesOfFiles(string $type)
    {
        $file = new UploadedFile(__DIR__.'/../../Fixtures/Controller/ArgumentResolver/UploadedFile/file-small.txt', 'file-small.txt');
        $denormalizer = new UploadedFileDenormalizer();

        $this->assertTrue($denormalizer->supportsDenormalization(new UploadedFileReference($file), $type));
        $this->assertSame($file, $denormalizer->denormalize(new UploadedFileReference($file), $type));
    }

    #[TestWith([\Stringable::class])]
    #[TestWith([\stdClass::class])]
    #[TestWith(['string'])]
    public function testDoesNotSupportOtherTypes(string $type)
    {
        $file = new UploadedFile(__DIR__.'/../../Fixtures/Controller/ArgumentResolver/UploadedFile/file-small.txt', 'file-small.txt');

        $this->assertFalse((new UploadedFileDenormalizer())->supportsDenormalization(new UploadedFileReference($file), $type));
    }

    public function testDenormalizeFailsForOtherTypesOfFiles()
    {
        $file = new UploadedFile(__DIR__.'/../../Fixtures/Controller/ArgumentResolver/UploadedFile/file-small.txt', 'file-small.txt');
        $denormalizer = new UploadedFileDenormalizer();

        $this->assertTrue($denormalizer->supportsDenormalization(new UploadedFileReference($file), \SplFileObject::class));

        try {
            $denormalizer->denormalize(new UploadedFileReference($file), \SplFileObject::class, null, ['deserialization_path' => 'image']);
            $this->fail(\sprintf('Expected "%s" to be thrown.', NotNormalizableValueException::class));
        } catch (NotNormalizableValueException $e) {
            $this->assertSame([\SplFileObject::class], $e->getExpectedTypes());
            $this->assertSame('image', $e->getPath());
        }
    }

    public function testDoesNotSupportOtherData()
    {
        $file = new UploadedFile(__DIR__.'/../../Fixtures/Controller/ArgumentResolver/UploadedFile/file-small.txt', 'file-small.txt');

        $this->assertFalse((new UploadedFileDenormalizer())->supportsDenormalization($file, UploadedFile::class));
        $this->assertFalse((new UploadedFileDenormalizer())->supportsDenormalization('file-small.txt', UploadedFile::class));
    }
}
