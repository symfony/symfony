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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\ImageValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<ImageValidator>
 */
#[RequiresPhpExtension('fileinfo')]
class ImageValidatorTest extends ConstraintValidatorTestCase
{
    protected string $path;
    protected string $image;
    protected string $imageLandscape;
    protected string $imagePortrait;
    protected string $image4By3;
    protected string $image16By9;
    protected string $imageCorrupted;
    protected string $notAnImage;

    protected function createValidator(): ImageValidator
    {
        return new ImageValidator();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->image = __DIR__.'/Fixtures/test.gif';
        $this->imageLandscape = __DIR__.'/Fixtures/test_landscape.gif';
        $this->imagePortrait = __DIR__.'/Fixtures/test_portrait.gif';
        $this->image4By3 = __DIR__.'/Fixtures/test_4by3.gif';
        $this->image16By9 = __DIR__.'/Fixtures/test_16by9.gif';
        $this->imageCorrupted = __DIR__.'/Fixtures/test_corrupted.gif';
        $this->notAnImage = __DIR__.'/Fixtures/ccc.txt';
    }

    public function testNullIsValid()
    {
        $this->validator->validate(null, new Image());

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validator->validate('', new Image());

        $this->assertNoViolation();
    }

    public function testValidImage()
    {
        $this->validator->validate($this->image, new Image());

        $this->assertNoViolation();
    }

    /**
     * Checks that the logic from FileValidator still works.
     */
    public function testFileNotFound()
    {
        $this->validator->validate('foobar', new Image(notFoundMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ file }}', '"foobar"')
            ->setCode(Image::NOT_FOUND_ERROR)
            ->assertRaised();
    }

    /**
     * Checks that the logic from FileValidator still works.
     */
    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testFileNotFoundDoctrineStyle()
    {
        $this->validator->validate('foobar', new Image([
            'notFoundMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ file }}', '"foobar"')
            ->setCode(Image::NOT_FOUND_ERROR)
            ->assertRaised();
    }

    public function testValidSize()
    {
        $constraint = new Image(
            minWidth: 1,
            maxWidth: 2,
            minHeight: 1,
            maxHeight: 2,
        );

        $this->validator->validate($this->image, $constraint);

        $this->assertNoViolation();
    }

    public function testWidthTooSmall()
    {
        $this->validator->validate($this->image, new Image(minWidth: 3, minWidthMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', '2')
            ->setParameter('{{ min_width }}', '3')
            ->setCode(Image::TOO_NARROW_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testWidthTooSmallDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'minWidth' => 3,
            'minWidthMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', '2')
            ->setParameter('{{ min_width }}', '3')
            ->setCode(Image::TOO_NARROW_ERROR)
            ->assertRaised();
    }

    public function testWidthTooBig()
    {
        $this->validator->validate($this->image, new Image(maxWidth: 1, maxWidthMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', '2')
            ->setParameter('{{ max_width }}', '1')
            ->setCode(Image::TOO_WIDE_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testWidthTooBigDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'maxWidth' => 1,
            'maxWidthMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', '2')
            ->setParameter('{{ max_width }}', '1')
            ->setCode(Image::TOO_WIDE_ERROR)
            ->assertRaised();
    }

    public function testHeightTooSmall()
    {
        $this->validator->validate($this->image, new Image(minHeight: 3, minHeightMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ min_height }}', '3')
            ->setCode(Image::TOO_LOW_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testHeightTooSmallDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'minHeight' => 3,
            'minHeightMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ min_height }}', '3')
            ->setCode(Image::TOO_LOW_ERROR)
            ->assertRaised();
    }

    public function testHeightTooBig()
    {
        $this->validator->validate($this->image, new Image(maxHeight: 1, maxHeightMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ max_height }}', '1')
            ->setCode(Image::TOO_HIGH_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testHeightTooBigDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'maxHeight' => 1,
            'maxHeightMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ max_height }}', '1')
            ->setCode(Image::TOO_HIGH_ERROR)
            ->assertRaised();
    }

    public function testPixelsTooFew()
    {
        $this->validator->validate($this->image, new Image(minPixels: 5, minPixelsMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ pixels }}', '4')
            ->setParameter('{{ min_pixels }}', '5')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ width }}', '2')
            ->setCode(Image::TOO_FEW_PIXEL_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testPixelsTooFewDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'minPixels' => 5,
            'minPixelsMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ pixels }}', '4')
            ->setParameter('{{ min_pixels }}', '5')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ width }}', '2')
            ->setCode(Image::TOO_FEW_PIXEL_ERROR)
            ->assertRaised();
    }

    public function testPixelsTooMany()
    {
        $this->validator->validate($this->image, new Image(maxPixels: 3, maxPixelsMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ pixels }}', '4')
            ->setParameter('{{ max_pixels }}', '3')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ width }}', '2')
            ->setCode(Image::TOO_MANY_PIXEL_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testPixelsTooManyDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'maxPixels' => 3,
            'maxPixelsMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ pixels }}', '4')
            ->setParameter('{{ max_pixels }}', '3')
            ->setParameter('{{ height }}', '2')
            ->setParameter('{{ width }}', '2')
            ->setCode(Image::TOO_MANY_PIXEL_ERROR)
            ->assertRaised();
    }

    public function testRatioTooSmall()
    {
        $this->validator->validate($this->image, new Image(minRatio: 2, minRatioMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ ratio }}', 1)
            ->setParameter('{{ min_ratio }}', 2)
            ->setCode(Image::RATIO_TOO_SMALL_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testRatioTooSmallDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'minRatio' => 2,
            'minRatioMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ ratio }}', 1)
            ->setParameter('{{ min_ratio }}', 2)
            ->setCode(Image::RATIO_TOO_SMALL_ERROR)
            ->assertRaised();
    }

    public function testRatioTooBig()
    {
        $this->validator->validate($this->image, new Image(maxRatio: 0.5, maxRatioMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ ratio }}', 1)
            ->setParameter('{{ max_ratio }}', 0.5)
            ->setCode(Image::RATIO_TOO_BIG_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testRatioTooBigDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'maxRatio' => 0.5,
            'maxRatioMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ ratio }}', 1)
            ->setParameter('{{ max_ratio }}', 0.5)
            ->setCode(Image::RATIO_TOO_BIG_ERROR)
            ->assertRaised();
    }

    public function testMaxRatioUsesTwoDecimalsOnly()
    {
        $constraint = new Image(maxRatio: 1.33);

        $this->validator->validate($this->image4By3, $constraint);

        $this->assertNoViolation();
    }

    public function testMinRatioUsesInputMoreDecimals()
    {
        $constraint = new Image(minRatio: 4 / 3);

        $this->validator->validate($this->image4By3, $constraint);

        $this->assertNoViolation();
    }

    public function testMaxRatioUsesInputMoreDecimals()
    {
        $constraint = new Image(maxRatio: 16 / 9);

        $this->validator->validate($this->image16By9, $constraint);

        $this->assertNoViolation();
    }

    public function testSquareNotAllowed()
    {
        $this->validator->validate($this->image, new Image(allowSquare: false, allowSquareMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 2)
            ->setParameter('{{ height }}', 2)
            ->setCode(Image::SQUARE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testSquareNotAllowedDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'allowSquare' => false,
            'allowSquareMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 2)
            ->setParameter('{{ height }}', 2)
            ->setCode(Image::SQUARE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    public function testLandscapeNotAllowed()
    {
        $this->validator->validate($this->imageLandscape, new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 2)
            ->setParameter('{{ height }}', 1)
            ->setCode(Image::LANDSCAPE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testLandscapeNotAllowedDoctrineStyle()
    {
        $this->validator->validate($this->imageLandscape, new Image([
            'allowLandscape' => false,
            'allowLandscapeMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 2)
            ->setParameter('{{ height }}', 1)
            ->setCode(Image::LANDSCAPE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    public function testPortraitNotAllowed()
    {
        $this->validator->validate($this->imagePortrait, new Image(allowPortrait: false, allowPortraitMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 1)
            ->setParameter('{{ height }}', 2)
            ->setCode(Image::PORTRAIT_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testPortraitNotAllowedDoctrineStyle()
    {
        $this->validator->validate($this->imagePortrait, new Image([
            'allowPortrait' => false,
            'allowPortraitMessage' => 'myMessage',
        ]));

        $this->buildViolation('myMessage')
            ->setParameter('{{ width }}', 1)
            ->setParameter('{{ height }}', 2)
            ->setCode(Image::PORTRAIT_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[RequiresPhpExtension('exif')]
    #[DataProvider('provideExifOrientations')]
    public function testDisplayedDimensionsDependOnTheExifOrientation(int $orientation, int $width, int $height)
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_exif_');
        file_put_contents($path, str_replace("\x12\x01\x03\0\x01\0\0\0\x06", "\x12\x01\x03\0\x01\0\0\0".\chr($orientation), file_get_contents(__DIR__.'/Fixtures/test_rotated.jpg')));

        try {
            $this->validator->validate($path, new Image(minPixels: 3, minPixelsMessage: 'myMessage'));
        } finally {
            unlink($path);
        }

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ pixels }}' => '2',
                '{{ min_pixels }}' => '3',
                '{{ height }}' => (string) $height,
                '{{ width }}' => (string) $width,
            ])
            ->setCode(Image::TOO_FEW_PIXEL_ERROR)
            ->assertRaised();
    }

    public static function provideExifOrientations(): iterable
    {
        foreach ([0, 1, 2, 3, 4, 9] as $orientation) {
            yield 'orientation '.$orientation => [$orientation, 2, 1];
        }

        foreach ([5, 6, 7, 8] as $orientation) {
            yield 'orientation '.$orientation => [$orientation, 1, 2];
        }
    }

    #[RequiresPhpExtension('exif')]
    #[TestWith(['test_rotated.jpg'])]
    #[TestWith(['test_rotated.tiff'])]
    public function testRotatedImageIsPortrait(string $image)
    {
        $this->validator->validate(new File(__DIR__.'/Fixtures/'.$image), new Image(allowPortrait: false, allowPortraitMessage: 'myMessage'));

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ width }}' => 1,
                '{{ height }}' => 2,
            ])
            ->setCode(Image::PORTRAIT_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[RequiresPhpExtension('exif')]
    public function testBrokenExifDataIsIgnored()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_exif_');
        file_put_contents($path, str_replace("II*\0\x08\0\0\0", "II*\0\xFF\xFF\0\0", file_get_contents(__DIR__.'/Fixtures/test_rotated.jpg')));

        try {
            $this->validator->validate($path, new Image(allowPortrait: false));
        } finally {
            unlink($path);
        }

        $this->assertNoViolation();
    }

    public function testCorrupted()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('This test require GD extension');
        }

        $constraint = new Image(detectCorrupted: true, corruptedMessage: 'myMessage');

        $this->validator->validate($this->image, $constraint);

        $this->assertNoViolation();

        $this->validator->validate($this->imageCorrupted, $constraint);

        $this->buildViolation('myMessage')
            ->setCode(Image::CORRUPTED_IMAGE_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testCorruptedDoctrineStyle()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('This test require GD extension');
        }

        $constraint = new Image([
            'detectCorrupted' => true,
            'corruptedMessage' => 'myMessage',
        ]);

        $this->validator->validate($this->image, $constraint);

        $this->assertNoViolation();

        $this->validator->validate($this->imageCorrupted, $constraint);

        $this->buildViolation('myMessage')
            ->setCode(Image::CORRUPTED_IMAGE_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideConstraintsRejectingCorruptedImage')]
    public function testCorruptionIsNotCheckedOnInvalidImage(Image $constraint, string $code, array $parameters)
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('This test require GD extension');
        }

        $this->validator->validate($this->imageCorrupted, $constraint);

        $this->buildViolation('myMessage')
            ->setParameters($parameters)
            ->setCode($code)
            ->assertRaised();
    }

    public static function provideConstraintsRejectingCorruptedImage(): iterable
    {
        yield 'Height too big' => [
            new Image(maxHeight: 4000, maxHeightMessage: 'myMessage', detectCorrupted: true),
            Image::TOO_HIGH_ERROR,
            [
                '{{ height }}' => '8292',
                '{{ max_height }}' => '4000',
            ],
        ];

        yield 'Too many pixels' => [
            new Image(maxPixels: 16000000, maxPixelsMessage: 'myMessage', detectCorrupted: true),
            Image::TOO_MANY_PIXEL_ERROR,
            [
                '{{ pixels }}' => '68757264',
                '{{ max_pixels }}' => '16000000',
                '{{ height }}' => '8292',
                '{{ width }}' => '8292',
            ],
        ];

        yield 'Ratio too big' => [
            new Image(maxRatio: 0.5, maxRatioMessage: 'myMessage', detectCorrupted: true),
            Image::RATIO_TOO_BIG_ERROR,
            [
                '{{ ratio }}' => '1',
                '{{ max_ratio }}' => '0.5',
            ],
        ];
    }

    public function testInvalidMimeType()
    {
        $this->validator->validate($this->notAnImage, $constraint = new Image());

        $this->assertSame('image/*', $constraint->mimeTypes);

        $this->buildViolation('This file is not a valid image.')
            ->setParameter('{{ file }}', \sprintf('"%s"', $this->notAnImage))
            ->setParameter('{{ type }}', '"text/plain"')
            ->setParameter('{{ types }}', '"image/*"')
            ->setParameter('{{ name }}', '"ccc.txt"')
            ->setCode(Image::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testValidMimeTypeAsString()
    {
        $this->validator->validate($this->image, new Image(mimeTypes: 'image/gif'));

        $this->assertNoViolation();
    }

    public function testInvalidMimeTypeAsString()
    {
        $this->validator->validate($this->image, new Image(mimeTypes: 'image/png'));

        $this->buildViolation('The mime type of the file is invalid ({{ type }}). Allowed mime types are {{ types }}.')
            ->setParameter('{{ file }}', \sprintf('"%s"', $this->image))
            ->setParameter('{{ type }}', '"image/gif"')
            ->setParameter('{{ types }}', '"image/png"')
            ->setParameter('{{ name }}', '"test.gif"')
            ->setCode(Image::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    public function testInvalidMimeTypeWithNarrowedSet()
    {
        $this->validator->validate($this->image, new Image(mimeTypes: [
            'image/jpeg',
            'image/png',
        ]));

        $this->buildViolation('The mime type of the file is invalid ({{ type }}). Allowed mime types are {{ types }}.')
            ->setParameter('{{ file }}', \sprintf('"%s"', $this->image))
            ->setParameter('{{ type }}', '"image/gif"')
            ->setParameter('{{ types }}', '"image/jpeg", "image/png"')
            ->setParameter('{{ name }}', '"test.gif"')
            ->setCode(Image::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testInvalidMimeTypeWithNarrowedSetDoctrineStyle()
    {
        $this->validator->validate($this->image, new Image([
            'mimeTypes' => [
                'image/jpeg',
                'image/png',
            ],
        ]));

        $this->buildViolation('The mime type of the file is invalid ({{ type }}). Allowed mime types are {{ types }}.')
            ->setParameter('{{ file }}', \sprintf('"%s"', $this->image))
            ->setParameter('{{ type }}', '"image/gif"')
            ->setParameter('{{ types }}', '"image/jpeg", "image/png"')
            ->setParameter('{{ name }}', '"test.gif"')
            ->setCode(Image::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideSvgWithViolation')]
    public function testSvgWithViolation(string $image, Image $constraint, string $violation, array $parameters = [])
    {
        $this->validator->validate($image, $constraint);

        $this->buildViolation('myMessage')
            ->setCode($violation)
            ->setParameters($parameters)
            ->assertRaised();
    }

    public static function provideSvgWithViolation(): iterable
    {
        yield 'No size svg' => [
            __DIR__.'/Fixtures/test_no_size.svg',
            new Image(allowLandscape: false, sizeNotDetectedMessage: 'myMessage'),
            Image::SIZE_NOT_DETECTED_ERROR,
        ];

        yield 'Landscape SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 500,
                '{{ height }}' => 200,
            ],
        ];

        yield 'Portrait SVG not allowed' => [
            __DIR__.'/Fixtures/test_portrait.svg',
            new Image(allowPortrait: false, allowPortraitMessage: 'myMessage'),
            Image::PORTRAIT_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 200,
                '{{ height }}' => 500,
            ],
        ];

        yield 'Square SVG not allowed' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(allowSquare: false, allowSquareMessage: 'myMessage'),
            Image::SQUARE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 500,
                '{{ height }}' => 500,
            ],
        ];

        yield 'Landscape with width attribute SVG allowed' => [
            __DIR__.'/Fixtures/test_landscape_width.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 600,
                '{{ height }}' => 240,
            ],
        ];

        yield 'Landscape with height attribute SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape_height.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 750,
                '{{ height }}' => 300,
            ],
        ];

        yield 'Landscape with width and height attribute SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape_width_height.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 600,
                '{{ height }}' => 300,
            ],
        ];

        yield 'Landscape with float width and height attribute SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape_float.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 600.5,
                '{{ height }}' => 300.25,
            ],
        ];

        yield 'Landscape with millimeter width and height attribute SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape_mm.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 96,
                '{{ height }}' => 48,
            ],
        ];

        yield 'Landscape with uppercase unit width and height attribute SVG not allowed' => [
            __DIR__.'/Fixtures/test_landscape_uppercase_unit.svg',
            new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'),
            Image::LANDSCAPE_NOT_ALLOWED_ERROR,
            [
                '{{ width }}' => 96,
                '{{ height }}' => 48,
            ],
        ];

        yield 'SVG Min ratio 2' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(minRatio: 2, minRatioMessage: 'myMessage'),
            Image::RATIO_TOO_SMALL_ERROR,
            [
                '{{ ratio }}' => '1',
                '{{ min_ratio }}' => '2',
            ],
        ];

        yield 'SVG Min ratio 0.5' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(maxRatio: 0.5, maxRatioMessage: 'myMessage'),
            Image::RATIO_TOO_BIG_ERROR,
            [
                '{{ ratio }}' => '1',
                '{{ max_ratio }}' => '0.5',
            ],
        ];
    }

    public static function provideSvgWithAttributeSpellings(): iterable
    {
        yield 'attributes ending with width' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50" stroke-width="2"></svg>'];
        yield 'attributes ending with height' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100" height="50" data-height="2"></svg>'];
        yield 'attributes ending with viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50" data-viewBox="0 0 1 1"></svg>'];
        yield 'width in another attribute' => ['<svg width="100" height="50" data-label=\' width="2"\'></svg>'];
        yield 'viewBox in another attribute' => ['<svg viewBox="0 0 100 50" data-label=\' viewBox="0 0 1 1"\'></svg>'];
        yield 'single quotes' => ["<svg xmlns='http://www.w3.org/2000/svg' width='100' height='50'></svg>"];
        yield 'single quotes in the viewBox' => ["<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 50'></svg>"];
        yield 'spaces around the equal sign' => ['<svg xmlns="http://www.w3.org/2000/svg" width = "100" height = "50"></svg>'];
        yield 'commas in the viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0,0,100,50"></svg>'];
        yield 'commas and spaces in the viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox=" 0 , 0 , 100 , 50 "></svg>'];
        yield 'several spaces in the viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0  0   100 50"></svg>'];
        yield 'prefixed root element' => ['<svg:svg xmlns:svg="http://www.w3.org/2000/svg" width="100" height="50"></svg:svg>'];
    }

    public static function provideSvgRootElements(): iterable
    {
        yield 'nested svg element' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50"><svg width="10" height="10"/></svg>'];
        yield 'svg element in a comment' => ['<?xml version="1.0"?><!-- <svg width="10" height="10"> --><svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"></svg>'];
        yield 'svg element in the doctype' => ['<!DOCTYPE svg [<!ENTITY icon "<svg width=\'10\' height=\'10\'/>">]><svg xmlns="http://www.w3.org/2000/svg" width="100" height="50"></svg>'];
        yield 'xml declaration, processing instruction, comment and doctype' => [<<<'SVG'
            <?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <?xml-stylesheet href="style.css" type="text/css"?>
            <!-- Generator: Adobe Illustrator 16.0.0, SVG Export Plug-In -->
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
                <!ENTITY ns_svg "http://www.w3.org/2000/svg">
            ]>
            <svg xmlns="&ns_svg;" width="100" height="50"></svg>
            SVG,
        ];
    }

    public static function provideSvgWithOneDimension(): iterable
    {
        yield 'width and viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100" viewBox="0 0 10 5"></svg>'];
        yield 'height and viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg" height="50" viewBox="0 0 10 5"></svg>'];
        yield 'percentage width' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="50" viewBox="0 0 10 5"></svg>'];
    }

    #[DataProvider('provideSvgWithAttributeSpellings')]
    #[DataProvider('provideSvgRootElements')]
    #[DataProvider('provideSvgWithOneDimension')]
    #[DataProvider('provideSvgWithLongNumbers')]
    public function testSvgSizeIsRead(string $svg)
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_svg_');
        file_put_contents($path, $svg);

        // a pattern that scans a run of digits once per digit of the run exceeds a low limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->validator->validate($path, new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
            unlink($path);
        }

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ width }}' => 100,
                '{{ height }}' => 50,
            ])
            ->setCode(Image::LANDSCAPE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    public static function provideSvgWithLongNumbers(): iterable
    {
        $digits = str_repeat('1', 500);
        $decimal = str_repeat('1', 250).'.'.str_repeat('1', 250);

        yield 'width' => ['<svg width="'.$digits.'x" width="100" height="50"/>'];
        yield 'height' => ['<svg height="'.$digits.'x" width="100" height="50"/>'];
        yield 'decimal width' => ['<svg width="'.$decimal.'x" width="100" height="50"/>'];
        yield 'viewBox' => ['<svg viewBox="0 0 '.$digits.'x 1" viewBox="0 0 100 50"/>'];
    }

    public function testSvgDimensionFromADecimalViewBoxIsRounded()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_svg_');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="24" viewBox="0 0 0.1 0.1"></svg>');

        try {
            $this->validator->validate($path, new Image(allowSquare: false, allowSquareMessage: 'myMessage'));
        } finally {
            unlink($path);
        }

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ width }}' => 24,
                '{{ height }}' => 24,
            ])
            ->setCode(Image::SQUARE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideSvgWithInvalidViewBox')]
    public function testSvgSizeIsNotDetected(string $svg)
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_svg_');
        file_put_contents($path, $svg);

        try {
            $this->validator->validate($path, new Image(allowLandscape: false, sizeNotDetectedMessage: 'myMessage'));
        } finally {
            unlink($path);
        }

        $this->buildViolation('myMessage')
            ->setCode(Image::SIZE_NOT_DETECTED_ERROR)
            ->assertRaised();
    }

    public static function provideSvgWithInvalidViewBox(): iterable
    {
        yield 'zero width' => ['<svg xmlns="http://www.w3.org/2000/svg" width="100" viewBox="0 0 0 5"></svg>'];
        yield 'negative height' => ['<svg xmlns="http://www.w3.org/2000/svg" height="50" viewBox="0 0 10 -5"></svg>'];
    }

    #[DataProvider('provideSvgWithoutViolation')]
    public function testSvgWithoutViolation(string $image, Image $constraint)
    {
        $this->validator->validate($image, $constraint);

        $this->assertNoViolation();
    }

    public static function provideSvgWithoutViolation(): iterable
    {
        yield 'Landscape SVG allowed' => [
            __DIR__.'/Fixtures/test_landscape.svg',
            new Image(allowLandscape: true, allowLandscapeMessage: 'myMessage'),
        ];

        yield 'Portrait SVG allowed' => [
            __DIR__.'/Fixtures/test_portrait.svg',
            new Image(allowPortrait: true, allowPortraitMessage: 'myMessage'),
        ];

        yield 'Square SVG allowed' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(allowSquare: true, allowSquareMessage: 'myMessage'),
        ];

        yield 'SVG Min ratio 1' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(minRatio: 1, minRatioMessage: 'myMessage'),
        ];

        yield 'SVG Max ratio 1' => [
            __DIR__.'/Fixtures/test_square.svg',
            new Image(maxRatio: 1, maxRatioMessage: 'myMessage'),
        ];
    }

    public function testSvgSizeIsReadAfterATagThatIsNotClosed()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf_svg_');
        file_put_contents($path, '<?xml version="1.0"?><!-- <svg'.str_repeat(' width="1" height="1" viewBox="0 0 1 1"', 500).' --><svg width="100" height="50"/>');

        // a pattern that scans the comment one character at a time exceeds a low limit
        $backtrackLimit = ini_set('pcre.backtrack_limit', '1000');

        try {
            $this->validator->validate($path, new Image(allowLandscape: false, allowLandscapeMessage: 'myMessage'));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
            unlink($path);
        }

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ width }}' => 100,
                '{{ height }}' => 50,
            ])
            ->setCode(Image::LANDSCAPE_NOT_ALLOWED_ERROR)
            ->assertRaised();
    }

    #[DataProvider('providerValidExtension')]
    public function testExtensionValid(string $name)
    {
        if (!class_exists(MimeTypes::class)) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $constraint = new Image(mimeTypes: [], extensions: ['gif'], extensionsMessage: 'myMessage');

        $this->validator->validate(new File(__DIR__.'/Fixtures/'.$name), $constraint);

        $this->assertNoViolation();
    }

    public static function providerValidExtension(): iterable
    {
        yield ['test.gif'];
        yield ['test.png.gif'];
    }

    #[DataProvider('provideInvalidExtension')]
    public function testExtensionInvalid(string $name, string $extension)
    {
        $path = __DIR__.'/Fixtures/'.$name;
        $constraint = new Image(extensions: ['png', 'svg'], extensionsMessage: 'myMessage');

        $this->validator->validate(new File($path), $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ extension }}' => '"'.$extension.'"',
                '{{ extensions }}' => '"png", "svg"',
                '{{ name }}' => '"'.$name.'"',
            ])
            ->setCode(Image::INVALID_EXTENSION_ERROR)
            ->assertRaised();
    }

    public static function provideInvalidExtension(): iterable
    {
        yield ['test.gif', 'gif'];
        yield ['test.png.gif', 'gif'];
    }

    public function testExtensionAutodetectMimeTypesInvalid()
    {
        if (!class_exists(MimeTypes::class)) {
            $this->markTestSkipped('Guessing the mime type is not possible');
        }

        $path = __DIR__.'/Fixtures/invalid-content.gif';
        $constraint = new Image(mimeTypesMessage: 'myMessage', extensions: ['gif']);

        $this->validator->validate(new File($path), $constraint);

        $this->buildViolation('myMessage')
            ->setParameters([
                '{{ file }}' => '"'.$path.'"',
                '{{ name }}' => '"invalid-content.gif"',
                '{{ type }}' => '"text/plain"',
                '{{ types }}' => '"image/gif"',
            ])
            ->setCode(Image::INVALID_MIME_TYPE_ERROR)
            ->assertRaised();
    }
}
