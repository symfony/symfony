<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Loader;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Translation\Dumper\MoFileDumper;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Loader\MoFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

class MoFileLoaderTest extends TestCase
{
    public function testLoad()
    {
        $loader = new MoFileLoader();
        $resource = __DIR__.'/../Fixtures/resources.mo';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals(['foo' => 'bar'], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadPlurals()
    {
        $loader = new MoFileLoader();
        $resource = __DIR__.'/../Fixtures/plurals.mo';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([
            'foo|foos' => 'bar|bars',
            '{0} no foos|one foo|%count% foos' => '{0} no bars|one bar|%count% bars',
        ], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLiteralPipesInPluralForms()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            $catalogue = new MessageCatalogue('en', ['messages' => ["file | view\0files | view" => "one | view\0many | view"]]);
            file_put_contents($resource, (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));

            $messages = (new MoFileLoader())->load($resource, 'en')->all('messages');
            $this->assertSame(['file || view|files || view' => 'one || view|many || view'], $messages);
        } finally {
            unlink($resource);
        }
    }

    public function testLoadNonExistingResource()
    {
        $this->expectException(NotFoundResourceException::class);

        (new MoFileLoader())->load(__DIR__.'/../Fixtures/non-existing.mo', 'en', 'domain1');
    }

    public function testLoadInvalidResource()
    {
        $this->expectException(InvalidResourceException::class);

        (new MoFileLoader())->load(__DIR__.'/../Fixtures/empty.mo', 'en', 'domain1');
    }

    public function testLoadZeroMessages()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => [
            '' => 'header',
            '0' => 'zero',
            'count' => '0',
            'empty' => '',
            'normal' => 'text',
        ]]);
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));

            $this->assertSame([0 => 'zero', 'count' => '0', 'normal' => 'text'], (new MoFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadBackslashes()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => [
            'path' => 'C:\\new\\table',
            'newline' => "a\nb",
        ]]);
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));

            $this->assertSame(['newline' => "a\nb", 'path' => 'C:\\new\\table'], (new MoFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadMessagesWithContext()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => [
            "button\4foo" => 'foo in button',
            'foo' => 'bar',
            "menu\4foo" => 'foo in menu',
            "menu\4file\0files" => "one\0many",
        ]]);
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));

            $this->assertSame([
                "button\4foo" => 'foo in button',
                'foo' => 'bar',
                "menu\4file|files" => 'one|many',
                "menu\4foo" => 'foo in menu',
                'file|files' => 'one|many',
            ], (new MoFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadEmptyTranslation()
    {
        $loader = new MoFileLoader();
        $resource = __DIR__.'/../Fixtures/empty-translation.mo';
        $catalogue = $loader->load($resource, 'en', 'message');

        $this->assertEquals([], $catalogue->all('message'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }
}
