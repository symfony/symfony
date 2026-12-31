<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Catalogue;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Catalogue\AbstractOperation;
use Symfony\Component\Translation\Dumper\PoFileDumper;
use Symfony\Component\Translation\Exception\LogicException;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\MessageCatalogueInterface;

abstract class AbstractOperationTestCase extends TestCase
{
    public function testGetEmptyDomains()
    {
        $this->assertEquals(
            [],
            $this->createOperation(
                new MessageCatalogue('en'),
                new MessageCatalogue('en')
            )->getDomains()
        );
    }

    public function testGetMergedDomains()
    {
        $this->assertEquals(
            ['a', 'b', 'c'],
            $this->createOperation(
                new MessageCatalogue('en', ['a' => [], 'b' => []]),
                new MessageCatalogue('en', ['b' => [], 'c' => []])
            )->getDomains()
        );
    }

    public function testGetMessagesFromUnknownDomain()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createOperation(
            new MessageCatalogue('en'),
            new MessageCatalogue('en')
        )->getMessages('domain');
    }

    public function testGetEmptyMessages()
    {
        $this->assertEquals(
            [],
            $this->createOperation(
                new MessageCatalogue('en', ['a' => []]),
                new MessageCatalogue('en')
            )->getMessages('a')
        );
    }

    public function testGetEmptyResult()
    {
        $this->assertEquals(
            new MessageCatalogue('en'),
            $this->createOperation(
                new MessageCatalogue('en'),
                new MessageCatalogue('en')
            )->getResult()
        );
    }

    public function testSourceAndTargetWithDifferentLocales()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Operated catalogues must belong to the same locale.');
        $this->createOperation(
            new MessageCatalogue('en'),
            new MessageCatalogue('fr')
        );
    }

    #[RequiresPhpExtension('intl')]
    public function testMovingMessagesToIntlDomainsKeepsCatalogueMetadata()
    {
        $target = new MessageCatalogue('en', ['messages' => ['foo' => 'bar']]);
        $target->setCatalogueMetadata('foo', 'bar');

        $operation = $this->createOperation(new MessageCatalogue('en'), $target);
        $operation->moveMessagesToIntlDomainsIfPossible();

        $this->assertSame(['foo' => 'bar'], $operation->getResult()->getCatalogueMetadata(domain: 'messages+intl-icu'));
    }

    #[RequiresPhpExtension('intl')]
    public function testMovingMessagesToIntlDomainsWhenTheTargetHasBothDomains()
    {
        $target = new MessageCatalogue('en', ['messages' => ['a' => 'A'], 'messages+intl-icu' => ['b' => 'B']]);

        $operation = $this->createOperation(new MessageCatalogue('en'), $target);
        $operation->moveMessagesToIntlDomainsIfPossible();
        $result = $operation->getResult();

        $this->assertEquals(['a' => 'A', 'b' => 'B'], $result->all('messages+intl-icu'));
        $this->assertEquals(['a' => 'A', 'b' => 'B'], $result->all('messages'));
        $this->assertSame([], $result->all('messages+intl-icu+intl-icu'));
    }

    #[RequiresPhpExtension('intl')]
    public function testMovingNewMessagesToIntlDomainsKeepsExistingNonIntlMessages()
    {
        $source = new MessageCatalogue('en', [
            'messages' => ['existing_plain' => 'Existing Plain'],
            'messages+intl-icu' => ['existing_intl' => 'Existing ICU'],
        ]);
        $source->setMetadata('existing_plain', ['sources' => ['src/Existing.php:1']]);
        $target = new MessageCatalogue('en', [
            'messages' => ['existing_plain' => 'Existing Plain', 'existing_intl' => 'Existing ICU', 'new_msg' => 'New Message'],
        ]);
        $target->setMetadata('new_msg', ['sources' => ['src/Checkout.php:3']]);

        $operation = $this->createOperation($source, $target);
        $operation->moveMessagesToIntlDomainsIfPossible(AbstractOperation::NEW_BATCH);
        $result = $operation->getResult();

        $this->assertSame(['existing_intl' => 'Existing ICU', 'new_msg' => 'New Message'], $result->all('messages+intl-icu'));
        $this->assertSame(['existing_intl' => 'Existing ICU', 'new_msg' => 'New Message', 'existing_plain' => 'Existing Plain'], $result->all('messages'));
        $this->assertNull($result->getMetadata('existing_plain', 'messages+intl-icu'));
        $this->assertStringContainsString("#: src/Checkout.php:3\nmsgid \"new_msg\"", (new PoFileDumper())->formatCatalogue($result, 'messages+intl-icu'));
    }

    abstract protected function createOperation(MessageCatalogueInterface $source, MessageCatalogueInterface $target): AbstractOperation;
}
