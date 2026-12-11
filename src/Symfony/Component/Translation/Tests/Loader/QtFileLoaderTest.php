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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Loader\QtFileLoader;

class QtFileLoaderTest extends TestCase
{
    public function testLoad()
    {
        $loader = new QtFileLoader();
        $resource = __DIR__.'/../Fixtures/resources.ts';
        $catalogue = $loader->load($resource, 'en', 'resources');

        $this->assertEquals([
            'foo' => 'bar',
            'foo_bar' => 'foobar',
            'bar_foo' => 'barfoo',
        ], $catalogue->all('resources'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadsOnlyMessagesFromTheRequestedContext()
    {
        $domain = 'Customer "messages"';
        $catalogue = (new QtFileLoader())->load(__DIR__.'/../Fixtures/contexts.ts', 'en', $domain);

        $this->assertSame(['title' => 'Welcome'], $catalogue->all($domain));
    }

    public function testLoadZeroTranslation()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'TS'
                <?xml version="1.0" encoding="utf-8"?>
                <TS version="2.1">
                  <context>
                    <name>messages</name>
                    <message>
                      <source>count</source>
                      <translation>0</translation>
                    </message>
                    <message>
                      <source>todo</source>
                      <translation type="unfinished"></translation>
                    </message>
                  </context>
                </TS>
                TS
            );

            $this->assertSame(['count' => '0'], (new QtFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testSkipObsoleteAndVanishedTranslations()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'TS'
                <?xml version="1.0" encoding="utf-8"?>
                <TS version="2.1">
                  <context>
                    <name>messages</name>
                    <message>
                      <source>old</source>
                      <translation type="obsolete">ancien</translation>
                    </message>
                    <message>
                      <source>gone</source>
                      <translation type="vanished">parti</translation>
                    </message>
                    <message>
                      <source>wip</source>
                      <translation type="unfinished">brouillon</translation>
                    </message>
                    <message>
                      <source>done</source>
                      <translation>fini</translation>
                    </message>
                  </context>
                </TS>
                TS
            );

            $this->assertSame(['wip' => 'brouillon', 'done' => 'fini'], (new QtFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadByteElements()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'TS'
                <?xml version="1.0" encoding="utf-8"?>
                <TS version="2.1">
                  <context>
                    <name>messages</name>
                    <message>
                      <source>a<byte value="xd"/>b</source>
                      <translation>c<byte value="x1f"/>d<byte value="9"/></translation>
                    </message>
                  </context>
                </TS>
                TS
            );

            $this->assertSame(["a\rb" => "c\x1fd\t"], (new QtFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadQtDoctype()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'TS'
                <?xml version="1.0" encoding="utf-8"?>
                <!DOCTYPE TS>
                <TS version="2.1" language="fr_FR">
                <context>
                    <name>messages</name>
                    <message>
                        <location filename="main.cpp" line="12"/>
                        <source>foo</source>
                        <translation>bar</translation>
                    </message>
                </context>
                </TS>
                TS
            );

            $this->assertSame(['foo' => 'bar'], (new QtFileLoader())->load($resource, 'fr')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    #[DataProvider('provideUnsafeDoctypes')]
    public function testLoadRejectsOtherDoctypes(string $doctype)
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n$doctype\n<TS version=\"2.1\"><context><name>messages</name><message><source>foo</source><translation>bar</translation></message></context></TS>");

            (new QtFileLoader())->load($resource, 'fr');
            $this->fail('An InvalidResourceException should have been thrown.');
        } catch (InvalidResourceException $e) {
            $this->assertSame('Document types are not allowed.', $e->getPrevious()?->getMessage());
        } finally {
            unlink($resource);
        }
    }

    public static function provideUnsafeDoctypes(): iterable
    {
        yield 'empty internal subset' => ['<!DOCTYPE TS []>'];
        yield 'entity declaration' => ['<!DOCTYPE TS [<!ENTITY foo "bar">]>'];
        yield 'external entity' => ['<!DOCTYPE TS [<!ENTITY foo SYSTEM "foo.xml">]>'];
        yield 'system id' => ['<!DOCTYPE TS SYSTEM "ts.dtd">'];
        yield 'public id' => ['<!DOCTYPE TS PUBLIC "-//Qt//DTD TS//EN" "ts.dtd">'];
        yield 'other root name' => ['<!DOCTYPE foo>'];
        yield 'second doctype' => ['<!DOCTYPE TS><!DOCTYPE TS [<!ENTITY foo "bar">]>'];
    }

    public function testLoadNonExistingResource()
    {
        $this->expectException(NotFoundResourceException::class);

        (new QtFileLoader())->load(__DIR__.'/../Fixtures/non-existing.ts', 'en', 'domain1');
    }

    public function testLoadNonLocalResource()
    {
        $this->expectException(InvalidResourceException::class);

        (new QtFileLoader())->load('http://domain1.com/resources.ts', 'en', 'domain1');
    }

    public function testLoadInvalidResource()
    {
        $this->expectException(InvalidResourceException::class);

        (new QtFileLoader())->load(__DIR__.'/../Fixtures/invalid-xml-resources.xlf', 'en', 'domain1');
    }

    public function testLoadEmptyResource()
    {
        $resource = __DIR__.'/../Fixtures/empty.xlf';

        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage(\sprintf('Unable to load "%s".', $resource));

        (new QtFileLoader())->load($resource, 'en', 'domain1');
    }
}
