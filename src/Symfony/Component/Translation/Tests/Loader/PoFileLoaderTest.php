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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Loader\PoFileLoader;

class PoFileLoaderTest extends TestCase
{
    public function testLoad()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/resources.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals(['foo' => 'bar', 'bar' => 'foo'], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadWithUtf8Bom()
    {
        $catalogue = (new PoFileLoader())->load(__DIR__.'/../Fixtures/utf8-bom.po', 'en');

        $this->assertSame(['foo' => 'bar', 'bar' => 'foo'], $catalogue->all('messages'));
    }

    public function testLoadPlurals()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/plurals.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([
            'foo|foos' => 'bar|bars',
            '{0} no foos|one foo|%count% foos' => '{0} no bars|one bar|%count% bars',
        ], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadPlainAndIndexedMsgstr()
    {
        $loader = new PoFileLoader();
        $catalogue = $loader->load(__DIR__.'/../Fixtures/plain-and-indexed-msgstr.po', 'en', 'domain1');

        $this->assertSame(['foo' => 'bar|bars', 'baz' => 'qux|-|'], $catalogue->all('domain1'));
    }

    public function testLoadDoesNothingIfEmpty()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/empty.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLiteralPipesInPluralForms()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'PO'
                msgid "file | view"
                msgid_plural "files | view"
                msgstr[0] "one | view"
                msgstr[1] "many | view"
                PO);

            $messages = (new PoFileLoader())->load($resource, 'en')->all('messages');
            $this->assertSame(['file || view|files || view' => 'one || view|many || view'], $messages);
        } finally {
            unlink($resource);
        }
    }

    public function testLoadNonExistingResource()
    {
        $this->expectException(NotFoundResourceException::class);

        (new PoFileLoader())->load(__DIR__.'/../Fixtures/non-existing.po', 'en', 'domain1');
    }

    public function testLoadZeroMessages()
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, <<<'PO'
                msgid ""
                msgstr "header"

                msgid "0"
                msgstr "zero"

                msgid "count"
                msgstr "0"

                msgid "empty"
                msgstr ""

                msgid "normal"
                msgstr "text"
                PO
            );

            $this->assertSame([0 => 'zero', 'count' => '0', 'empty' => '', 'normal' => 'text'], (new PoFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadEmptyTranslation()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/empty-translation.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals(['foo' => ''], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadMessagesWithoutMsgstr()
    {
        $loader = new PoFileLoader();
        $catalogue = $loader->load(__DIR__.'/../Fixtures/missing-msgstr.po', 'en', 'domain1');

        $this->assertSame(['foo' => '-', 'bar|bars' => '-', 'baz' => 'qux'], $catalogue->all('domain1'));
    }

    public function testEscapedId()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/escaped-id.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $messages = $catalogue->all('domain1');
        $this->assertArrayHasKey('escaped "foo"', $messages);
        $this->assertEquals('escaped "bar"', $messages['escaped "foo"']);
    }

    public function testEscapedIdPlurals()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/escaped-id-plurals.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $messages = $catalogue->all('domain1');
        $this->assertArrayHasKey('escaped "foo"|escaped "foos"', $messages);
        $this->assertEquals('escaped "bar"|escaped "bars"', $messages['escaped "foo"|escaped "foos"']);
    }

    public function testSkipFuzzyTranslations()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/fuzzy-translations.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $messages = $catalogue->all('domain1');
        $this->assertArrayHasKey('foo1', $messages);
        $this->assertArrayNotHasKey('foo2', $messages);
        $this->assertArrayNotHasKey('Hello %s', $messages);
        $this->assertArrayHasKey('foo3', $messages);
    }

    public function testSkipFuzzyTranslationsWithoutBlankLines()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/fuzzy-translations-no-blank-lines.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([
            'foo2' => 'bar2',
            'foo3' => 'bar3',
            'after obsolete' => 'bar',
        ], $catalogue->all('domain1'));
    }

    public function testLoadContextsIntoMetadata()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/contexts.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([
            'foo1' => 'bar1',
            'foo2' => 'bar2',
            'foo3' => 'bar3',
        ], $catalogue->all('domain1'));

        $this->assertEquals(['context' => 'menu'], $catalogue->getMetadata('foo1', 'domain1'));
        $this->assertNull($catalogue->getMetadata('foo2', 'domain1'));
        $this->assertEquals(['context' => 'multi-line context'], $catalogue->getMetadata('foo3', 'domain1'));
    }

    public function testLoadThrowsWhenTheSameMessageHasDifferentContexts()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/contexts-ambiguous.po';

        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage('The "foo" message is defined twice with different contexts ("menu" and "sidebar"), which is not supported because contexts are ignored in message keys.');

        $loader->load($resource, 'en', 'domain1');
    }

    public function testLoadKeepsTheSameMessageDefinedTwiceWithTheSameContext()
    {
        $loader = new PoFileLoader();
        $catalogue = $loader->load(__DIR__.'/../Fixtures/contexts-repeated.po', 'en', 'domain1');

        $this->assertSame(['foo' => 'bar2'], $catalogue->all('domain1'));
        $this->assertSame(['context' => 'menu'], $catalogue->getMetadata('foo', 'domain1'));
    }

    #[TestWith(['contexts-with-and-without.po'])]
    #[TestWith(['contexts-with-then-without.po'])]
    public function testLoadThrowsWhenTheSameMessageIsDefinedWithAndWithoutContext(string $fixture)
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/'.$fixture;

        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage('The "foo" message is defined both with and without a context, which is not supported because contexts are ignored in message keys.');

        $loader->load($resource, 'en', 'domain1');
    }

    public function testMissingPlurals()
    {
        $loader = new PoFileLoader();
        $resource = __DIR__.'/../Fixtures/missing-plurals.po';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([
            'foo|foos' => '-|bar|-|bars',
        ], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
    }
}
