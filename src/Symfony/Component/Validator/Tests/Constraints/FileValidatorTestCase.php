<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\FileValidator;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

abstract class FileValidatorTestCase extends ConstraintValidatorTestCase
{
    protected string $path;
    protected $file;

    protected function createValidator(): FileValidator
    {
        return new FileValidator();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'sf_validator_'.hash('xxh32', __FILE__);
        $this->file = fopen($this->path, 'w');
        fwrite($this->file, ' ', 1);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (\is_resource($this->file)) {
            fclose($this->file);
        }

        if (file_exists($this->path)) {
            @unlink($this->path);
        }

        $this->file = null;
    }

    public function testNullIsValid()
    {
        $this->validator->validate(null, new File());

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validator->validate('', new File());

        $this->assertNoViolation();
    }

    public function testExpectsStringCompatibleTypeOrFile()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->validator->validate(new \stdClass(), new File());
    }

    public function testValidFile()
    {
        $this->validator->validate($this->path, new File());

        $this->assertNoViolation();
    }

    public function testValidUploadedfile()
    {
        file_put_contents($this->path, '1');
        $file = new UploadedFile($this->path, 'originalName', null, null, true);
        $this->validator->validate($file, new File());

        $this->assertNoViolation();
    }

    public static function provideMaxSizeExceededTests()
    {
        // We have various interesting limit - size combinations to test.
        // Assume a limit of 1000 bytes (1 kB). Then the following table
        // lists the violation messages for different file sizes:
        // -----------+--------------------------------------------------------
        // Size       | Violation Message
        // -----------+--------------------------------------------------------
        // 1000 bytes | No violation
        // 1001 bytes | "Size of 1001 bytes exceeded limit of 1000 bytes"
        // 1004 bytes | "Size of 1004 bytes exceeded limit of 1000 bytes"
        //            | NOT: "Size of 1 kB exceeded limit of 1 kB"
        // 1005 bytes | "Size of 1.01 kB exceeded limit of 1 kB"
        // -----------+--------------------------------------------------------

        // As you see, we have two interesting borders:

        // 1000/1001 - The border as of which a violation occurs
        // 1004/1005 - The border as of which the message can be rounded to kB

        // Analogous for kB/MB.

        // Prior to Symfony 2.5, violation messages are always displayed in the
        // same unit used to specify the limit.

        // As of Symfony 2.5, the above logic is implemented.
        return [
            // limit in bytes
            [1001, 1000, '1001', '1000', 'bytes'],
            [1004, 1000, '1004', '1000', 'bytes'],
            [1005, 1000, '1.01', '1', 'kB'],

            [1000001, 1000000, '1000001', '1000000', 'bytes'],
            [1004999, 1000000, '1005', '1000', 'kB'],
            [1005000, 1000000, '1.01', '1', 'MB'],

            // limit in kB
            [1001, '1k', '1001', '1000', 'bytes'],
            [1004, '1k', '1004', '1000', 'bytes'],
            [1005, '1k', '1.01', '1', 'kB'],

            [1000001, '1000k', '1000001', '1000000', 'bytes'],
            [1004999, '1000k', '1005', '1000', 'kB'],
            [1005000, '1000k', '1.01', '1', 'MB'],

            // limit in MB
            [1000001, '1M', '1000001', '1000000', 'bytes'],
            [1004999, '1M', '1005', '1000', 'kB'],
            [1005000, '1M', '1.01', '1', 'MB'],

            // limit in KiB
            [1025, '1Ki', '1025', '1024', 'bytes'],
            [1029, '1Ki', '1029', '1024', 'bytes'],
            [1030, '1Ki', '1.01', '1', 'KiB'],

            [1048577, '1024Ki', '1048577', '1048576', 'bytes'],
            [1053818, '1024Ki', '1029.12', '1024', 'KiB'],
            [1053819, '1024Ki', '1.01', '1', 'MiB'],

            // limit in MiB
            [1048577, '1Mi', '1048577', '1048576', 'bytes'],
            [1053818, '1Mi', '1029.12', '1024', 'KiB'],
            [1053819, '1Mi', '1.01', '1', 'MiB'],

            // $limit < $coef, @see FileValidator::factorizeSizes()
            [169632, '100k', '169.63', '100', 'kB'],
            [1000001, '990k', '1000', '990', 'kB'],
            [123, '80', '123', '80', 'bytes'],
        ];
    }

    #[DataProvider('provideMaxSizeExceededTests')]
    public function testMaxSizeExceeded($bytesWritten, $limit, $sizeAsString, $limitAsString, $suffix)
    {
        fseek($this->file, $bytesWritten - 1, \SEEK_SET);
        fwrite($this->file, '0');
        fclose($this->file);

        $constraint = new File(
            maxSize: $limit,
            maxSizeMessage: 'myMessage',
        );

        $this->validator->validate($this->getFile($this->path), $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ limit }}', $limitAsString)
            ->setParameter('{{ size }}', $sizeAsString)
            ->setParameter('{{ suffix }}', $suffix)
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::TOO_LARGE_ERROR)
            ->assertRaised();
    }

    public static function provideMaxSizeNotExceededTests()
    {
        return [
            // 0 has no effect
            [100, 0],

            // limit in bytes
            [1000, 1000],
            [1000000, 1000000],

            // limit in kB
            [1000, '1k'],
            [1000000, '1000k'],

            // limit in MB
            [1000000, '1M'],

            // limit in KiB
            [1024, '1Ki'],
            [1048576, '1024Ki'],

            // limit in MiB
            [1048576, '1Mi'],
        ];
    }

    #[DataProvider('provideMaxSizeNotExceededTests')]
    public function testMaxSizeNotExceeded($bytesWritten, $limit)
    {
        fseek($this->file, $bytesWritten - 1, \SEEK_SET);
        fwrite($this->file, '0');
        fclose($this->file);

        $constraint = new File(
            maxSize: $limit,
            maxSizeMessage: 'myMessage',
        );

        $this->validator->validate($this->getFile($this->path), $constraint);

        $this->assertNoViolation();
    }

    public function testInvalidMaxSize()
    {
        $this->expectException(ConstraintDefinitionException::class);
        new File(maxSize: '1abc');
    }

    public static function provideBinaryFormatTests()
    {
        return [
            [11, 10, null, '11', '10', 'bytes'],
            [11, 10, true, '11', '10', 'bytes'],
            [11, 10, false, '11', '10', 'bytes'],

            // round(size) == 1.01kB, limit == 1kB
            [ceil(1000 * 1.01), 1000, null, '1.01', '1', 'kB'],
            [ceil(1000 * 1.01), '1k', null, '1.01', '1', 'kB'],
            [ceil(1024 * 1.01), '1Ki', null, '1.01', '1', 'KiB'],

            [ceil(1024 * 1.01), 1024, true, '1.01', '1', 'KiB'],
            [ceil(1024 * 1.01 * 1000), '1024k', true, '1010', '1000', 'KiB'],
            [ceil(1024 * 1.01), '1Ki', true, '1.01', '1', 'KiB'],

            [ceil(1000 * 1.01), 1000, false, '1.01', '1', 'kB'],
            [ceil(1000 * 1.01), '1k', false, '1.01', '1', 'kB'],
            [ceil(1024 * 1.01 * 10), '10Ki', false, '10.34', '10.24', 'kB'],
        ];
    }

    #[DataProvider('provideBinaryFormatTests')]
    public function testBinaryFormat($bytesWritten, $limit, $binaryFormat, $sizeAsString, $limitAsString, $suffix)
    {
        fseek($this->file, $bytesWritten - 1, \SEEK_SET);
        fwrite($this->file, '0');
        fclose($this->file);

        $constraint = new File(
            maxSize: $limit,
            binaryFormat: $binaryFormat,
            maxSizeMessage: 'myMessage',
        );

        $this->validator->validate($this->getFile($this->path), $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ limit }}', $limitAsString)
            ->setParameter('{{ size }}', $sizeAsString)
            ->setParameter('{{ suffix }}', $suffix)
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::TOO_LARGE_ERROR)
            ->assertRaised();
    }

    public function testBinaryFormatNamed()
    {
        fseek($this->file, 10, \SEEK_SET);
        fwrite($this->file, '0');
        fclose($this->file);

        $constraint = new File(maxSize: 10, binaryFormat: true, maxSizeMessage: 'myMessage');

        $this->validator->validate($this->getFile($this->path), $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ limit }}', '10')
            ->setParameter('{{ size }}', '11')
            ->setParameter('{{ suffix }}', 'bytes')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::TOO_LARGE_ERROR)
            ->assertRaised();
    }

    public function testValidMimeType()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn('image/jpg');

        $constraint = new File(mimeTypes: ['image/png', 'image/jpg']);

        $this->validator->validate($file, $constraint);

        $this->assertNoViolation();
    }

    public function testValidWildcardMimeType()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn('image/jpg');

        $constraint = new File(mimeTypes: ['image/*']);

        $this->validator->validate($file, $constraint);

        $this->assertNoViolation();
    }

    public function testInvalidMimeType()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn('application/pdf');

        $this->validator->validate($file, new File(mimeTypes: ['image/png', 'image/jpg'], mimeTypesMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ type }}', '"application/pdf"')
            ->setParameter('{{ types }}', '"image/png", "image/jpg"')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testInvalidMimeTypeDoctrineStyle()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn('application/pdf');

        $this->validator->validate($file, new File([
            'mimeTypes' => ['image/png', 'image/jpg'],
            'mimeTypesMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ type }}', '"application/pdf"')
            ->setParameter('{{ types }}', '"image/png", "image/jpg"')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testInvalidWildcardMimeType()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn('application/pdf');

        $constraint = new File(
            mimeTypes: ['image/*', 'image/jpg'],
            mimeTypesMessage: 'myMessage',
        );

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ type }}', '"application/pdf"')
            ->setParameter('{{ types }}', '"image/*", "image/jpg"')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testUnknownMimeTypeIsInvalid()
    {
        $file = $this
            ->getMockBuilder(\Symfony\Component\HttpFoundation\File\File::class)
            ->setConstructorArgs([__DIR__.'/Fixtures/foo'])
            ->getMock();
        $file
            ->expects($this->once())
            ->method('getPathname')
            ->willReturn($this->path);
        $file
            ->expects($this->once())
            ->method('getMimeType')
            ->willReturn(null);

        $constraint = new File(
            mimeTypes: ['image/*', 'image/jpg'],
            mimeTypesMessage: 'myMessage',
        );

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameter('{{ type }}', 'null')
            ->setParameter('{{ types }}', '"image/*", "image/jpg"')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testDisallowEmpty()
    {
        ftruncate($this->file, 0);

        $this->validator->validate($this->getFile($this->path), new File(disallowEmptyMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::EMPTY_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDisallowEmptyDoctrineStyle()
    {
        ftruncate($this->file, 0);

        $this->validator->validate($this->getFile($this->path), new File([
            'disallowEmptyMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ file }}', '"'.$this->path.'"')
            ->setParameter('{{ name }}', '"'.basename($this->path).'"')
            ->setCode(File::EMPTY_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideUploadedFileViolations')]
    public function testUploadedFileViolationsUseClientOriginalName(array $options, string $content, string $code, array $parameters)
    {
        file_put_contents($this->path, $content);
        $file = new UploadedFile($this->path, 'originalName.txt', null, null, true);

        if (isset($options['mimeTypes'])) {
            try {
                $file->getMimeType();
            } catch (\LogicException $e) {
                $this->markTestSkipped('Guessing the mime type is not possible');
            }
        }

        $this->validator->validate($file, new File(...$options));

        $this->buildViolation('myMessage')
            ->setParameters($parameters + [
                '{{ file }}' => '"originalName.txt"',
                '{{ name }}' => '"originalName.txt"',
            ])
            ->setCode($code)
            ->assertRaised();
    }

    public static function provideUploadedFileViolations(): iterable
    {
        yield 'empty' => [['disallowEmptyMessage' => 'myMessage'], '', File::EMPTY_ERROR, []];

        yield 'too large' => [['maxSize' => 10, 'maxSizeMessage' => 'myMessage'], '01234567890', File::TOO_LARGE_ERROR, [
            '{{ size }}' => '11',
            '{{ limit }}' => '10',
            '{{ suffix }}' => 'bytes',
        ]];

        yield 'mime type' => [['mimeTypes' => ['image/gif'], 'mimeTypesMessage' => 'myMessage'], '01234567890', File::INVALID_MIME_TYPE_ERROR, [
            '{{ type }}' => '"text/plain"',
            '{{ types }}' => '"image/gif"',
        ]];

        yield 'extension' => [['extensions' => ['gif'], 'extensionsMessage' => 'myMessage'], '01234567890', File::INVALID_EXTENSION_ERROR, [
            '{{ extension }}' => '"txt"',
            '{{ extensions }}' => '"gif"',
        ]];
    }

    public function testUploadedFileNotFoundUsesClientOriginalName()
    {
        $file = new UploadedFile($this->path, 'originalName.txt', null, null, true);
        fclose($this->file);
        unlink($this->path);

        $this->validator->validate($file, new File(notFoundMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ file }}', '"originalName.txt"')
            ->setCode(File::NOT_FOUND_ERROR)
            ->assertRaised();
    }

    #[DataProvider('uploadedFileErrorProvider')]
    public function testUploadedFileError($error, $message, array $params = [], $maxSize = null)
    {
        $file = new UploadedFile(tempnam(sys_get_temp_dir(), 'file-validator-test-'), 'originalName', 'mime', $error);

        $constraint = new File(...[
            $message => 'myMessage',
            'maxSize' => $maxSize,
        ]);

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters($params)
            ->setCode($error)
            ->assertRaised();
    }

    public static function uploadedFileErrorProvider()
    {
        $tests = [
            [(string) \UPLOAD_ERR_FORM_SIZE, 'uploadFormSizeErrorMessage'],
            [(string) \UPLOAD_ERR_PARTIAL, 'uploadPartialErrorMessage'],
            [(string) \UPLOAD_ERR_NO_FILE, 'uploadNoFileErrorMessage'],
            [(string) \UPLOAD_ERR_NO_TMP_DIR, 'uploadNoTmpDirErrorMessage'],
            [(string) \UPLOAD_ERR_CANT_WRITE, 'uploadCantWriteErrorMessage'],
            [(string) \UPLOAD_ERR_EXTENSION, 'uploadExtensionErrorMessage'],
        ];

        if (class_exists(UploadedFile::class)) {
            // when no maxSize is specified on constraint, it should use the ini value
            $tests[] = [(string) \UPLOAD_ERR_INI_SIZE, 'uploadIniSizeErrorMessage', [
                '{{ limit }}' => UploadedFile::getMaxFilesize() / 1048576,
                '{{ suffix }}' => 'MiB',
            ]];

            // it should use the smaller limitation (maxSize option in this case)
            $tests[] = [(string) \UPLOAD_ERR_INI_SIZE, 'uploadIniSizeErrorMessage', [
                '{{ limit }}' => 1,
                '{{ suffix }}' => 'bytes',
            ], '1'];

            // access FileValidator::factorizeSizes() private method to format max file size
            $reflection = new \ReflectionClass(new FileValidator());
            $method = $reflection->getMethod('factorizeSizes');
            [, $limit, $suffix] = $method->invokeArgs(new FileValidator(), [0, UploadedFile::getMaxFilesize(), false]);

            // it correctly parses the maxSize option and not only uses simple string comparison
            // 1000G should be bigger than the ini value
            $tests[] = [(string) \UPLOAD_ERR_INI_SIZE, 'uploadIniSizeErrorMessage', [
                '{{ limit }}' => $limit,
                '{{ suffix }}' => $suffix,
            ], '1000G'];

            $tests[] = [(string) \UPLOAD_ERR_INI_SIZE, 'uploadIniSizeErrorMessage', [
                '{{ limit }}' => '100',
                '{{ suffix }}' => 'kB',
            ], '100K'];
        }

        return $tests;
    }

    public function testNegativeMaxSize()
    {
        $file = new File();

        $this->expectException(ConstraintDefinitionException::class);
        $this->expectExceptionMessage('"-1" is not a valid maximum size.');

        $file->maxSize = -1;
    }

    #[DataProvider('providerValidExtension')]
    public function testExtensionValid(string $name)
    {
        $path = __DIR__.'/Fixtures/'.$name;
        $file = new \Symfony\Component\HttpFoundation\File\File($path);

        try {
            $file->getMimeType();
        } catch (\LogicException $e) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new File(mimeTypes: [], extensions: ['gif', 'txt'], extensionsMessage: 'myMessage');

        $this->validator->validate($file, $constraint);

        $this->assertNoViolation();
    }

    public static function providerValidExtension(): iterable
    {
        yield ['test.gif'];
        yield ['test.png.gif'];
        yield ['ccc.txt'];
        yield ['uppercased-extension.TXT'];
    }

    #[DataProvider('provideInvalidExtension')]
    public function testExtensionInvalid(string $name, string $extension)
    {
        $path = __DIR__.'/Fixtures/'.$name;
        $file = new \Symfony\Component\HttpFoundation\File\File($path);

        $constraint = new File(extensions: ['png', 'svg'], extensionsMessage: 'myMessage');

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ extension }}' => '"'.$extension.'"',
                '{{ extensions }}' => '"png", "svg"',
                '{{ name }}' => '"'.$name.'"',
            ])
            ->setCode(File::INVALID_EXTENSION_ERROR)
            ->assertRaised();
    }

    public static function provideInvalidExtension(): iterable
    {
        yield ['test.gif', 'gif'];
        yield ['test.png.gif', 'gif'];
        yield ['bar', ''];
    }

    public function testExtensionAutodetectMimeTypesInvalid()
    {
        $path = __DIR__.'/Fixtures/invalid-content.gif';
        $file = new \Symfony\Component\HttpFoundation\File\File($path);

        try {
            $file->getMimeType();
        } catch (\LogicException $e) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new File(mimeTypesMessage: 'myMessage', extensions: ['gif']);

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ name }}' => '"invalid-content.gif"',
                '{{ type }}' => '"text/plain"',
                '{{ types }}' => '"image/gif"',
            ])
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testExtensionTypesIncoherent()
    {
        $path = __DIR__.'/Fixtures/invalid-content.gif';
        $file = new \Symfony\Component\HttpFoundation\File\File($path);

        try {
            $file->getMimeType();
        } catch (\LogicException $e) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new File(mimeTypesMessage: 'myMessage', extensions: ['gif', 'txt']);

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ name }}' => '"invalid-content.gif"',
                '{{ type }}' => '"text/plain"',
                '{{ types }}' => '"image/gif"',
            ])
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testExtensionsAndMimeTypesWithoutCommonValue()
    {
        $path = __DIR__.'/Fixtures/test.gif';
        $file = new \Symfony\Component\HttpFoundation\File\File($path);

        try {
            $file->getMimeType();
        } catch (\LogicException $e) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new File(mimeTypes: ['application/pdf'], mimeTypesMessage: 'myMessage', extensions: ['gif']);

        $this->validator->validate($file, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ name }}' => '"test.gif"',
                '{{ type }}' => '"image/gif"',
                '{{ types }}' => '"application/pdf"',
            ])
            ->setCode(File::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testUploadedFileExtensions()
    {
        $file = new UploadedFile(__DIR__.'/Fixtures/bar', 'bar.txt', 'text/plain', \UPLOAD_ERR_OK, true);

        try {
            $file->getMimeType();
        } catch (\LogicException $e) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new File(mimeTypesMessage: 'myMessage', extensions: ['txt']);

        $this->validator->validate($file, $constraint);

        $this->assertNoViolation();
    }

    #[DataProvider('provideFilenameMaxLengthIsTooLong')]
    public function testFilenameMaxLengthIsTooLong(File $constraintFile, string $filename, string $messageViolation)
    {
        file_put_contents($this->path, '1');

        $file = new UploadedFile($this->path, $filename, null, null, true);
        $this->validator->validate($file, $constraintFile);

        $this->buildViolation($messageViolation)
            ->setParameters([
                '{{ filename_max_length }}' => $constraintFile->filenameMaxLength,
            ])
            ->setCode(File::FILENAME_TOO_LONG)
            ->setPlural($constraintFile->filenameMaxLength)
            ->assertRaised();
    }

    public static function provideFilenameMaxLengthIsTooLong(): \Generator
    {
        yield 'Codepoints and UTF-8 : default' => [
            new File(filenameMaxLength: 30),
            'myFileWithATooLongOriginalFileName',
            'The filename is too long. It should have {{ filename_max_length }} character or less.|The filename is too long. It should have {{ filename_max_length }} characters or less.',
        ];

        yield 'Codepoints and UTF-8: custom error message' => [
            new File(filenameMaxLength: 20, filenameTooLongMessage: 'myMessage'),
            'myFileWithATooLongOriginalFileName',
            'myMessage',
        ];

        yield 'Graphemes' => [
            new File(filenameMaxLength: 1, filenameCountUnit: File::FILENAME_COUNT_GRAPHEMES, filenameTooLongMessage: 'myMessage'),
            "A\u{0300}A\u{0300}",
            'myMessage',
        ];

        yield 'Bytes' => [
            new File(filenameMaxLength: 5, filenameCountUnit: File::FILENAME_COUNT_BYTES, filenameTooLongMessage: 'myMessage'),
            "A\u{0300}A\u{0300}",
            'myMessage',
        ];
    }

    #[DataProvider('provideFilenameCountUnit')]
    public function testValidCountUnitFilenameMaxLength(int $maxLength, string $countUnit)
    {
        file_put_contents($this->path, '1');

        $file = new UploadedFile($this->path, "A\u{0300}", null, null, true);
        $this->validator->validate($file, new File(filenameMaxLength: $maxLength, filenameCountUnit: $countUnit));

        $this->assertNoViolation();
    }

    #[DataProvider('provideFilenameCharset')]
    public function testFilenameCharset(string $filename, string $charset, bool $isValid)
    {
        file_put_contents($this->path, '1');

        $file = new UploadedFile($this->path, $filename, null, null, true);
        $this->validator->validate($file, new File(filenameCharset: $charset, filenameCharsetMessage: 'myMessage'));

        if ($isValid) {
            $this->assertNoViolation();
        } else {
            $this->buildViolation('myMessage')
                ->setParameter('{{ name }}', '"'.$filename.'"')
                ->setParameter('{{ charset }}', $charset)
                ->setCode(File::FILENAME_INVALID_CHARACTERS)
                ->assertRaised();
        }
    }

    public static function provideFilenameCountUnit(): array
    {
        return [
            'graphemes' => [1, File::FILENAME_COUNT_GRAPHEMES],
            'codepoints' => [2, File::FILENAME_COUNT_CODEPOINTS],
            'bytes' => [3, File::FILENAME_COUNT_BYTES],
        ];
    }

    public static function provideFilenameCharset(): array
    {
        return [
            ['é', 'utf8', true],
            ["\xE9", 'CP1252', true],
            ["\xE9", 'XXX', false],
            ["\xE9", 'utf8', false],
        ];
    }

    #[DataProvider('provideDefaultFilenameCharsetWithInternalEncoding')]
    public function testDefaultFilenameCharsetIgnoresMbInternalEncoding(string $filename, string $countUnit, string $internalEncoding, bool $isValid)
    {
        file_put_contents($this->path, '1');

        $previousEncoding = mb_internal_encoding();
        mb_internal_encoding($internalEncoding);

        try {
            $file = new UploadedFile($this->path, $filename, null, null, true);
            $this->validator->validate($file, new File(filenameCountUnit: $countUnit, filenameCharsetMessage: 'myMessage'));
        } finally {
            mb_internal_encoding($previousEncoding);
        }

        if ($isValid) {
            $this->assertNoViolation();
        } else {
            $this->buildViolation('myMessage')
                ->setParameter('{{ name }}', '"'.$filename.'"')
                ->setParameter('{{ charset }}', 'UTF-8')
                ->setCode(File::FILENAME_INVALID_CHARACTERS)
                ->assertRaised();
        }
    }

    public static function provideDefaultFilenameCharsetWithInternalEncoding(): array
    {
        return [
            'valid UTF-8 codepoints with ASCII internal encoding' => ['café.txt', File::FILENAME_COUNT_CODEPOINTS, 'ASCII', true],
            'valid UTF-8 graphemes with ASCII internal encoding' => ['café.txt', File::FILENAME_COUNT_GRAPHEMES, 'ASCII', true],
            'invalid UTF-8 codepoints with ISO-8859-1 internal encoding' => ["\x80\xFF.txt", File::FILENAME_COUNT_CODEPOINTS, 'ISO-8859-1', false],
            'invalid UTF-8 graphemes with ISO-8859-1 internal encoding' => ["\x80\xFF.txt", File::FILENAME_COUNT_GRAPHEMES, 'ISO-8859-1', false],
        ];
    }

    abstract protected function getFile($filename);
}
