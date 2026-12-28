<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\ResourceInterface;
use Symfony\Component\Translation\Exception\LogicException;
use Symfony\Component\Translation\MessageCatalogue;

class MessageCatalogueTest extends TestCase
{
    public function testGetLocale()
    {
        $catalogue = new MessageCatalogue('en');

        $this->assertEquals('en', $catalogue->getLocale());
    }

    public function testGetDomains()
    {
        $catalogue = new MessageCatalogue('en', ['domain1' => [], 'domain2' => [], 'domain2+intl-icu' => [], 'domain3+intl-icu' => []]);

        $this->assertEquals(['domain1', 'domain2', 'domain3'], $catalogue->getDomains());
    }

    public function testAll()
    {
        $catalogue = new MessageCatalogue('en', $messages = ['domain1' => ['foo' => 'foo'], 'domain2' => ['bar' => 'bar']]);

        $this->assertEquals(['foo' => 'foo'], $catalogue->all('domain1'));
        $this->assertEquals([], $catalogue->all('domain88'));
        $this->assertEquals($messages, $catalogue->all());

        $messages = ['domain1+intl-icu' => ['foo' => 'bar']] + $messages + [
            'domain2+intl-icu' => ['bar' => 'foo'],
            'domain3+intl-icu' => ['biz' => 'biz'],
        ];
        $catalogue = new MessageCatalogue('en', $messages);

        $this->assertEquals(['foo' => 'bar'], $catalogue->all('domain1'));
        $this->assertEquals(['bar' => 'foo'], $catalogue->all('domain2'));
        $this->assertEquals(['biz' => 'biz'], $catalogue->all('domain3'));

        $messages = [
            'domain1' => ['foo' => 'bar'],
            'domain2' => ['bar' => 'foo'],
            'domain3' => ['biz' => 'biz'],
        ];
        $this->assertEquals($messages, $catalogue->all());
    }

    public function testAllIntlIcu()
    {
        $messages = [
            'domain1+intl-icu' => ['foo' => 'bar'],
            'domain2+intl-icu' => ['bar' => 'foo'],
            'domain2' => ['biz' => 'biz'],
        ];
        $catalogue = new MessageCatalogue('en', $messages);

        // separated domains
        $this->assertSame(['foo' => 'bar'], $catalogue->all('domain1+intl-icu'));
        $this->assertSame(['bar' => 'foo'], $catalogue->all('domain2+intl-icu'));

        // merged, intl-icu ignored
        $this->assertSame(['bar' => 'foo', 'biz' => 'biz'], $catalogue->all('domain2'));

        // intl-icu ignored
        $messagesExpected = [
            'domain1' => ['foo' => 'bar'],
            'domain2' => ['bar' => 'foo', 'biz' => 'biz'],
        ];
        $this->assertSame($messagesExpected, $catalogue->all());
    }

    public function testHas()
    {
        $catalogue = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo'], 'domain2+intl-icu' => ['bar' => 'bar']]);

        $this->assertTrue($catalogue->has('foo', 'domain1'));
        $this->assertTrue($catalogue->has('bar', 'domain2'));
        $this->assertFalse($catalogue->has('bar', 'domain1'));
        $this->assertFalse($catalogue->has('foo', 'domain88'));
    }

    public function testGetSet()
    {
        $catalogue = new MessageCatalogue('en', ['domain1' => ['foo' => 'original'], 'domain2' => ['bar' => 'regular'], 'domain2+intl-icu' => ['bar' => 'ICU']]);
        $catalogue->set('foo1', 'added', 'domain1');

        $this->assertSame('original', $catalogue->get('foo', 'domain1'));
        $this->assertSame('added', $catalogue->get('foo1', 'domain1'));
        $this->assertSame('ICU', $catalogue->get('bar', 'domain2'));
    }

    public function testAdd()
    {
        $catalogue = new MessageCatalogue('en', ['domain1' => ['foo' => 'original'], 'domain2' => ['foo' => 'other']]);
        $catalogue->add(['foo1' => 'added'], 'domain1');

        $this->assertSame('original', $catalogue->get('foo', 'domain1'));
        $this->assertSame('added', $catalogue->get('foo1', 'domain1'));

        $catalogue->add(['foo' => 'bar'], 'domain1');
        $this->assertSame('bar', $catalogue->get('foo', 'domain1'));
        $this->assertSame('added', $catalogue->get('foo1', 'domain1'));
        $this->assertSame('other', $catalogue->get('foo', 'domain2'));

        $catalogue->add(['foo' => 'bar'], 'domain88');
        $this->assertSame('bar', $catalogue->get('foo', 'domain88'));
    }

    public function testAddIntlIcu()
    {
        $catalogue = new MessageCatalogue('en', ['domain1+intl-icu' => ['foo' => 'original']]);
        $catalogue->add(['foo1' => 'added'], 'domain1');
        $catalogue->add(['foo' => 'bar'], 'domain1');

        $this->assertSame('bar', $catalogue->get('foo', 'domain1'));
        $this->assertSame('added', $catalogue->get('foo1', 'domain1'));
    }

    public function testReplace()
    {
        $catalogue = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo'], 'domain1+intl-icu' => ['bar' => 'bar']]);
        $catalogue->replace($messages = ['foo1' => 'foo1'], 'domain1');

        $this->assertEquals($messages, $catalogue->all('domain1'));
    }

    public function testReplacingWithEmptyMessagesClearsBothVariants()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ['a' => 'A'], 'messages+intl-icu' => ['b' => 'B']]);
        $catalogue->replace([]);

        $this->assertFalse($catalogue->defines('a'));
        $this->assertFalse($catalogue->defines('b'));
    }

    public function testReplacingOneDomainLeavesOtherDomainsIntact()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ['a' => 'A'], 'errors' => ['a' => 'Error']]);
        $catalogue->replace([], 'errors');

        $this->assertSame('A', $catalogue->get('a'));
        $this->assertFalse($catalogue->defines('a', 'errors'));
    }

    public function testReplacingMessagesRevealsFallback()
    {
        $catalogue = new MessageCatalogue('fr', ['messages' => ['hello' => 'Bonjour']]);
        $catalogue->addFallbackCatalogue(new MessageCatalogue('en', ['messages' => ['hello' => 'Hello']]));
        $catalogue->replace([]);

        $this->assertSame('Hello', $catalogue->get('hello'));
    }

    public function testAddCatalogue()
    {
        $r = $this->createStub(ResourceInterface::class);
        $r->method('__toString')->willReturn('r');

        $r1 = $this->createStub(ResourceInterface::class);
        $r1->method('__toString')->willReturn('r1');

        $catalogue = new MessageCatalogue('en', ['domain1' => ['foo' => 'existing']]);
        $catalogue->addResource($r);

        $catalogue1 = new MessageCatalogue('en', ['domain1' => ['foo1' => 'imported'], 'domain2+intl-icu' => ['bar' => 'imported ICU']]);
        $catalogue1->addResource($r1);

        $catalogue->addCatalogue($catalogue1);

        $this->assertSame('existing', $catalogue->get('foo', 'domain1'));
        $this->assertSame('imported', $catalogue->get('foo1', 'domain1'));
        $this->assertSame('imported ICU', $catalogue->get('bar', 'domain2'));
        $this->assertSame('imported ICU', $catalogue->get('bar', 'domain2+intl-icu'));

        $this->assertEquals([$r, $r1], $catalogue->getResources());
    }

    public function testAddCatalogueKeepsIcuPriorityAndMessageOrder()
    {
        $catalogue = new MessageCatalogue('en', [
            'messages' => ['overlap' => 'old', 'existing' => 'existing'],
            'messages+intl-icu' => ['oldIcu' => 'existing ICU', 'plain' => 'old ICU'],
        ]);
        $source = new MessageCatalogue('en', [
            'messages' => ['plain' => 'new plain', 'overlap' => 'new plain overlap', 'last' => 'last'],
            'messages+intl-icu' => ['overlap' => 'new ICU overlap', 'newIcu' => 'new ICU'],
        ]);

        $catalogue->addCatalogue($source);

        $this->assertSame(['oldIcu' => 'existing ICU', 'overlap' => 'new ICU overlap', 'newIcu' => 'new ICU'], $catalogue->all('messages+intl-icu'));
        $this->assertSame([
            'oldIcu' => 'existing ICU',
            'overlap' => 'new ICU overlap',
            'newIcu' => 'new ICU',
            'existing' => 'existing',
            'plain' => 'new plain',
            'last' => 'last',
        ], $catalogue->all('messages'));
    }

    public function testLocalMessageTakesPrecedenceOverFallbackIcuMessage()
    {
        $catalogue = new MessageCatalogue('fr', ['shop' => ['cart' => 'Panier']]);
        $catalogue->addFallbackCatalogue(new MessageCatalogue('en', ['shop+intl-icu' => ['cart' => 'Cart']]));

        $this->assertSame('Panier', $catalogue->get('cart', 'shop'));
    }

    public function testLocalIcuMessageTakesPrecedenceOverFallbackMessage()
    {
        $catalogue = new MessageCatalogue('fr', ['shop+intl-icu' => ['cart' => 'Panier']]);
        $catalogue->addFallbackCatalogue(new MessageCatalogue('en', ['shop' => ['cart' => 'Cart']]));

        $this->assertSame('Panier', $catalogue->get('cart', 'shop'));
        $this->assertTrue($catalogue->defines('cart', 'shop'));
    }

    public function testIcuMessageOnlyDefinedInFallback()
    {
        $catalogue = new MessageCatalogue('fr');
        $catalogue->addFallbackCatalogue(new MessageCatalogue('en', ['shop+intl-icu' => ['cart' => 'Cart']]));

        $this->assertSame('Cart', $catalogue->get('cart', 'shop'));
        $this->assertTrue($catalogue->has('cart', 'shop'));
        $this->assertFalse($catalogue->defines('cart', 'shop'));
    }

    public function testAddFallbackCatalogue()
    {
        $r = $this->createStub(ResourceInterface::class);
        $r->method('__toString')->willReturn('r');

        $r1 = $this->createStub(ResourceInterface::class);
        $r1->method('__toString')->willReturn('r1');

        $r2 = $this->createStub(ResourceInterface::class);
        $r2->method('__toString')->willReturn('r2');

        $catalogue = new MessageCatalogue('fr_FR', ['shop' => ['price' => 'Prix TTC']]);
        $catalogue->addResource($r);

        $catalogue1 = new MessageCatalogue('fr', ['shop' => ['price' => 'Prix', 'cart' => 'Panier']]);
        $catalogue1->addResource($r1);

        $catalogue2 = new MessageCatalogue('en', ['shop+intl-icu' => ['cart' => 'Cart', 'checkout' => 'Proceed to checkout']]);
        $catalogue2->addResource($r2);

        $catalogue->addFallbackCatalogue($catalogue1);
        $catalogue1->addFallbackCatalogue($catalogue2);

        $this->assertTrue($catalogue->defines('price', 'shop'));
        $this->assertSame('Prix TTC', $catalogue->get('price', 'shop'));
        $this->assertSame('Panier', $catalogue->get('cart', 'shop'));
        $this->assertSame('Proceed to checkout', $catalogue->get('checkout', 'shop'));
        $this->assertTrue($catalogue->has('checkout', 'shop'));
        $this->assertFalse($catalogue->defines('checkout', 'shop'));
        $this->assertTrue($catalogue2->defines('checkout', 'shop'));

        $this->assertFalse($catalogue->has('checkout'));
        $this->assertSame('checkout', $catalogue->get('checkout'));

        $this->assertEquals([$r, $r1, $r2], $catalogue->getResources());
    }

    public function testAddFallbackCatalogueWithParentCircularReference()
    {
        $main = new MessageCatalogue('en_US');
        $fallback = new MessageCatalogue('fr_FR');

        $fallback->addFallbackCatalogue($main);

        $this->expectException(LogicException::class);

        $main->addFallbackCatalogue($fallback);
    }

    public function testAddFallbackCatalogueWithFallbackCircularReference()
    {
        $fr = new MessageCatalogue('fr');
        $en = new MessageCatalogue('en');
        $es = new MessageCatalogue('es');

        $fr->addFallbackCatalogue($en);
        $es->addFallbackCatalogue($en);

        $this->expectException(LogicException::class);

        $en->addFallbackCatalogue($fr);
    }

    public function testAddCatalogueWhenLocaleIsNotTheSameAsTheCurrentOne()
    {
        $catalogue = new MessageCatalogue('en');

        $this->expectException(LogicException::class);

        $catalogue->addCatalogue(new MessageCatalogue('fr', []));
    }

    public function testGetAddResource()
    {
        $catalogue = new MessageCatalogue('en');
        $r = $this->createStub(ResourceInterface::class);
        $r->method('__toString')->willReturn('r');
        $catalogue->addResource($r);
        $catalogue->addResource($r);
        $r1 = $this->createStub(ResourceInterface::class);
        $r1->method('__toString')->willReturn('r1');
        $catalogue->addResource($r1);

        $this->assertEquals([$r, $r1], $catalogue->getResources());
    }

    public function testDeleteMetadataForOneKey()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setMetadata('title', 'keep');
        $catalogue->setMetadata('body', []);
        $this->assertSame([], $catalogue->getMetadata('body'));

        $catalogue->deleteMetadata('body');

        $this->assertNull($catalogue->getMetadata('body'));
        $this->assertSame('keep', $catalogue->getMetadata('title'));
    }

    public function testDeleteMetadataForMissingDomainLeavesOtherDomainsIntact()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setMetadata('title', 'keep');

        $catalogue->deleteMetadata('title', 'missing');

        $this->assertNull($catalogue->getMetadata('title', 'missing'));
        $this->assertSame(['messages' => ['title' => 'keep']], $catalogue->getMetadata('', ''));
    }

    public function testDeleteMetadataWithEmptyKeyClearsOnlyTheGivenDomain()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setMetadata('title', 'keep');
        $catalogue->setMetadata('title', 'first', 'admin');
        $catalogue->setMetadata('body', 'second', 'admin');

        $catalogue->deleteMetadata('', 'admin');

        $this->assertSame(['messages' => ['title' => 'keep']], $catalogue->getMetadata('', ''));
    }

    public function testDeleteMetadataWithoutArgumentsClearsOnlyTheDefaultDomain()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setMetadata('title', 'remove');
        $catalogue->setMetadata('title', 'keep', 'admin');

        $catalogue->deleteMetadata();

        $this->assertSame(['admin' => ['title' => 'keep']], $catalogue->getMetadata('', ''));
    }

    public function testDeleteMetadataWithEmptyDomainClearsAllDomains()
    {
        $catalogue = new MessageCatalogue('en');
        $this->assertSame([], $catalogue->getMetadata('', ''));
        $catalogue->setMetadata('title', 'first');
        $catalogue->setMetadata('body', 'second', 'admin');

        $catalogue->deleteMetadata('', '');

        $this->assertSame([], $catalogue->getMetadata('', ''));
    }

    public function testCatalogueMetadataWithZeroKey()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setCatalogueMetadata('0', 'zero');
        $catalogue->setCatalogueMetadata('other', 'value');

        $this->assertSame('zero', $catalogue->getCatalogueMetadata('0'));
        $this->assertSame([0 => 'zero', 'other' => 'value'], $catalogue->getCatalogueMetadata());

        $catalogue->deleteCatalogueMetadata('0');

        $this->assertNull($catalogue->getCatalogueMetadata('0'));
        $this->assertSame('value', $catalogue->getCatalogueMetadata('other'));
    }

    public function testCatalogueMetadataWithZeroDomain()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->setCatalogueMetadata('key', 'zero domain', '0');
        $catalogue->setCatalogueMetadata('other', 'keep', '0');
        $catalogue->setCatalogueMetadata('key', 'default domain');

        $this->assertSame('zero domain', $catalogue->getCatalogueMetadata('key', '0'));
        $this->assertSame(['key' => 'zero domain', 'other' => 'keep'], $catalogue->getCatalogueMetadata('', '0'));

        $catalogue->deleteCatalogueMetadata('key', '0');

        $this->assertNull($catalogue->getCatalogueMetadata('key', '0'));
        $this->assertSame('keep', $catalogue->getCatalogueMetadata('other', '0'));
        $this->assertSame('default domain', $catalogue->getCatalogueMetadata('key'));

        $catalogue->deleteCatalogueMetadata('', '0');

        $this->assertSame(['messages' => ['key' => 'default domain']], $catalogue->getCatalogueMetadata('', ''));

        $catalogue->deleteCatalogueMetadata('', '');

        $this->assertSame([], $catalogue->getCatalogueMetadata('', ''));
    }

    public function testMetadataMerge()
    {
        $cat1 = new MessageCatalogue('en');
        $cat1->setMetadata('a', 'b');
        $this->assertEquals(['messages' => ['a' => 'b']], $cat1->getMetadata('', ''), 'Cat1 contains messages metadata.');

        $cat2 = new MessageCatalogue('en');
        $cat2->setMetadata('b', 'c', 'domain');
        $this->assertEquals(['domain' => ['b' => 'c']], $cat2->getMetadata('', ''), 'Cat2 contains domain metadata.');

        $cat1->addCatalogue($cat2);
        $this->assertEquals(['messages' => ['a' => 'b'], 'domain' => ['b' => 'c']], $cat1->getMetadata('', ''), 'Cat1 contains merged metadata.');
    }
}
