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
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\TranslatorBag;

class TranslatorBagTest extends TestCase
{
    public function testAll()
    {
        $catalogue = new MessageCatalogue('en', $messages = ['domain1' => ['foo' => 'foo'], 'domain2' => ['bar' => 'bar']]);

        $bag = new TranslatorBag();
        $bag->addCatalogue($catalogue);

        $this->assertEquals(['en' => $messages], $this->getAllMessagesFromTranslatorBag($bag));

        $messages = ['domain1+intl-icu' => ['foo' => 'bar']] + $messages + [
            'domain2+intl-icu' => ['bar' => 'foo'],
            'domain3+intl-icu' => ['biz' => 'biz'],
        ];
        $catalogue = new MessageCatalogue('en', $messages);

        $bag = new TranslatorBag();
        $bag->addCatalogue($catalogue);

        $this->assertEquals([
            'en' => [
                'domain1' => ['foo' => 'bar'],
                'domain2' => ['bar' => 'foo'],
                'domain3' => ['biz' => 'biz'],
            ],
        ], $this->getAllMessagesFromTranslatorBag($bag));
    }

    public function testDiff()
    {
        $catalogueA = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo', 'bar' => 'bar'], 'domain2' => ['baz' => 'baz', 'qux' => 'qux']]);

        $bagA = new TranslatorBag();
        $bagA->addCatalogue($catalogueA);

        $catalogueB = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo'], 'domain2' => ['baz' => 'baz', 'corge' => 'corge']]);

        $bagB = new TranslatorBag();
        $bagB->addCatalogue($catalogueB);

        $bagResult = $bagA->diff($bagB);

        $this->assertEquals([
            'en' => [
                'domain1' => ['bar' => 'bar'],
                'domain2' => ['qux' => 'qux'],
            ],
        ], $this->getAllMessagesFromTranslatorBag($bagResult));
    }

    public function testDiffWithIntlDomain()
    {
        $catalogueA = new MessageCatalogue('en', [
            'domain1+intl-icu' => ['foo' => 'foo', 'bar' => 'bar'],
            'domain2' => ['baz' => 'baz', 'qux' => 'qux'],
        ]);

        $bagA = new TranslatorBag();
        $bagA->addCatalogue($catalogueA);

        $catalogueB = new MessageCatalogue('en', [
            'domain1' => ['foo' => 'foo'],
            'domain2' => ['baz' => 'baz', 'corge' => 'corge'],
        ]);

        $bagB = new TranslatorBag();
        $bagB->addCatalogue($catalogueB);

        $bagResult = $bagA->diff($bagB);

        $this->assertEquals([
            'en' => [
                'domain1' => ['bar' => 'bar'],
                'domain2' => ['qux' => 'qux'],
            ],
        ], $this->getAllMessagesFromTranslatorBag($bagResult));
    }

    public function testDiffKeepsMetadata()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ['foo' => 'Foo', 'bar' => 'Bar'], 'messages+intl-icu' => ['baz' => '{n} baz']]);
        $catalogue->setMetadata('foo', ['notes' => [['content' => 'Foo note']]]);
        $catalogue->setMetadata('bar', ['notes' => [['content' => 'Bar note']]]);
        $catalogue->setMetadata('baz', ['notes' => [['content' => 'Baz note']]], 'messages+intl-icu');
        $bag = new TranslatorBag();
        $bag->addCatalogue($catalogue);

        $otherBag = new TranslatorBag();
        $otherBag->addCatalogue(new MessageCatalogue('en', ['messages' => ['foo' => 'Foo']]));

        $this->assertSame([
            'baz' => ['notes' => [['content' => 'Baz note']]],
            'bar' => ['notes' => [['content' => 'Bar note']]],
        ], $bag->diff($otherBag)->getCatalogue('en')->getMetadata());
    }

    public function testIntersect()
    {
        $catalogueA = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo', 'bar' => 'bar'], 'domain2' => ['baz' => 'baz', 'qux' => 'qux']]);

        $bagA = new TranslatorBag();
        $bagA->addCatalogue($catalogueA);

        $catalogueB = new MessageCatalogue('en', ['domain1' => ['foo' => 'foo', 'baz' => 'baz'], 'domain2' => ['baz' => 'baz', 'corge' => 'corge']]);

        $bagB = new TranslatorBag();
        $bagB->addCatalogue($catalogueB);

        $bagResult = $bagA->intersect($bagB);

        $this->assertEquals([
            'en' => [
                'domain1' => ['foo' => 'foo'],
                'domain2' => ['baz' => 'baz'],
            ],
        ], $this->getAllMessagesFromTranslatorBag($bagResult));
    }

    public function testIntersectKeepsMessagesWithTheSameTextAsMessagesOfTheOtherBagOnly()
    {
        $bagA = new TranslatorBag();
        $bagA->addCatalogue(new MessageCatalogue('en', ['messages' => ['foo' => 'same']]));

        $bagB = new TranslatorBag();
        $bagB->addCatalogue(new MessageCatalogue('en', ['messages' => ['foo' => 'old', 'bar' => 'same']]));

        $this->assertSame(['en' => ['messages' => ['foo' => 'same']]], $this->getAllMessagesFromTranslatorBag($bagA->intersect($bagB)));
    }

    public function testIntersectKeepsMetadata()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ['foo' => 'Foo', 'bar' => 'Bar']]);
        $catalogue->setMetadata('foo', ['notes' => [['content' => 'Foo note']]]);
        $catalogue->setMetadata('bar', ['notes' => [['content' => 'Bar note']]]);
        $bag = new TranslatorBag();
        $bag->addCatalogue($catalogue);

        $otherCatalogue = new MessageCatalogue('en', ['messages' => ['foo' => 'Old foo']]);
        $otherCatalogue->setMetadata('foo', ['notes' => [['content' => 'Old note']]]);
        $otherBag = new TranslatorBag();
        $otherBag->addCatalogue($otherCatalogue);

        $this->assertSame(['foo' => ['notes' => [['content' => 'Foo note']]]], $bag->intersect($otherBag)->getCatalogue('en')->getMetadata());
    }

    private function getAllMessagesFromTranslatorBag(TranslatorBag $translatorBag): array
    {
        $allMessages = [];
        foreach ($translatorBag->getCatalogues() as $catalogue) {
            $allMessages[$catalogue->getLocale()] = $catalogue->all();
        }

        return $allMessages;
    }
}
