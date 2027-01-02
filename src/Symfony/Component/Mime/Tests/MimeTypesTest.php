<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Mime\Exception\RuntimeException;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;

#[RequiresPhpExtension('fileinfo')]
class MimeTypesTest extends AbstractMimeTypeGuesserTestCase
{
    protected function getGuesser(): MimeTypeGuesserInterface
    {
        return new MimeTypes();
    }

    public function testUnsupportedGuesser()
    {
        $guesser = $this->getGuesser();
        $guesser->registerGuesser(new class implements MimeTypeGuesserInterface {
            public function isGuesserSupported(): bool
            {
                return false;
            }

            public function guessMimeType(string $mimeType): ?string
            {
                throw new RuntimeException('Should never be called.');
            }
        });
        $this->assertEquals('image/gif', $guesser->guessMimeType(__DIR__.'/Fixtures/mimetypes/test'));
    }

    public function testGetExtensions()
    {
        $mt = new MimeTypes();
        $this->assertSame(['mbox'], $mt->getExtensions('application/mbox'));
        $this->assertSame(['ai', 'eps', 'ps'], $mt->getExtensions('application/postscript'));
        $this->assertContains('svg', $mt->getExtensions('image/svg+xml'));
        $this->assertContains('svg', $mt->getExtensions('image/svg'));
        $this->assertSame([], $mt->getExtensions('application/whatever-symfony'));
    }

    public function testGetMimeTypes()
    {
        $mt = new MimeTypes();
        $this->assertSame(['application/mbox'], $mt->getMimeTypes('mbox'));
        $this->assertContains('application/postscript', $mt->getMimeTypes('ai'));
        $this->assertContains('application/postscript', $mt->getMimeTypes('ps'));
        $this->assertContains('image/svg+xml', $mt->getMimeTypes('svg'));
        $this->assertContains('image/svg', $mt->getMimeTypes('svg'));
        $this->assertSame([], $mt->getMimeTypes('symfony'));
    }

    #[TestWith(['mp4', 'video/mp4'])]
    #[TestWith(['mpg4', 'video/mpg4'])]
    #[TestWith(['mp3', 'audio/mpeg'])]
    #[TestWith(['jpg', 'image/jpeg'])]
    #[TestWith(['wmv', 'video/x-ms-wmv'])]
    public function testPreferredMimeType(string $extension, string $mimeType)
    {
        $this->assertSame($mimeType, (new MimeTypes())->getMimeTypes($extension)[0]);
    }

    #[TestWith(['audio/aac', 'aac'])]
    #[TestWith(['application/yaml', 'yaml'])]
    #[TestWith(['image/jpeg', 'jpg'])]
    public function testPreferredExtension(string $mimeType, string $extension)
    {
        $this->assertSame($extension, (new MimeTypes())->getExtensions($mimeType)[0]);
    }

    public function testCustomMimeTypes()
    {
        $mt = new MimeTypes([
            'text/bar' => ['foo'],
            'text/baz' => ['foo', 'moof'],
        ]);
        $this->assertContains('text/bar', $mt->getMimeTypes('foo'));
        $this->assertContains('text/baz', $mt->getMimeTypes('foo'));
        $this->assertSame(['foo', 'moof'], $mt->getExtensions('text/baz'));
    }

    public function testCsvExtension()
    {
        $mt = new MimeTypes();

        $mime = $mt->guessMimeType(__DIR__.'/Fixtures/mimetypes/abc.csv');
        $this->assertContains($mime, ['application/csv', 'text/csv']);
        $this->assertSame(['csv'], $mt->getExtensions($mime));
    }

    public function testFontTypes()
    {
        $mt = new MimeTypes();

        $this->assertSame(['ttf', 'otf'], $mt->getExtensions('font/sfnt'));
        $this->assertSame(['otf'], $mt->getExtensions('application/vnd.ms-opentype'));
        $this->assertContains('font/sfnt', $mt->getMimeTypes('ttf'));
        $this->assertContains('font/sfnt', $mt->getMimeTypes('otf'));
        $this->assertContains('application/vnd.ms-opentype', $mt->getMimeTypes('otf'));
        $this->assertSame('font/otf', $mt->getMimeTypes('otf')[0]);
    }
}
