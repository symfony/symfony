<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Descriptor;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Descriptor\XmlDescriptor;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

class XmlDescriptorTest extends AbstractDescriptorTestCase
{
    public function testDescribeCommandWithAmpersandsInUsages()
    {
        $command = (new Command('foo'))->setAliases(['foo&bar'])->addUsage('--filter="a&b"');

        $this->assertStringContainsString('<usage>foo --filter="a&amp;b"</usage>', (new XmlDescriptor())->getCommandDocument($command)->saveXML());
        $this->assertStringContainsString('<usage>foo&amp;bar</usage>', (new XmlDescriptor())->getCommandDocument($command, true)->saveXML());
    }

    #[DataProvider('provideDefaultValues')]
    public function testDescribeDefaultValues(mixed $default, array $expected)
    {
        $document = (new XmlDescriptor())->getInputDefinitionDocument(new InputDefinition([
            new InputArgument('foo', InputArgument::OPTIONAL, '', $default),
            new InputOption('bar', null, InputOption::VALUE_REQUIRED, '', $default),
        ]));

        $defaults = $document->getElementsByTagName('defaults');

        $this->assertCount(2, $defaults);

        foreach ($defaults as $node) {
            $this->assertSame($expected, \array_map(static fn ($default) => $default->textContent, iterator_to_array($node->getElementsByTagName('default'))));
        }
    }

    public static function provideDefaultValues(): iterable
    {
        yield 'null' => [null, []];
        yield 'zero' => [0, ['0']];
        yield 'float zero' => [0.0, ['0']];
        yield 'zero string' => ['0', ['0']];
        yield 'empty string' => ['', ['']];
        yield 'false' => [false, ['false']];
        yield 'integer' => [3, ['3']];
    }

    protected function getDescriptor()
    {
        return new XmlDescriptor();
    }

    protected static function getFormat()
    {
        return 'xml';
    }
}
