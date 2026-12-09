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

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Descriptor\XmlDescriptor;

class XmlDescriptorTest extends AbstractDescriptorTestCase
{
    public function testDescribeCommandWithAmpersandsInUsages()
    {
        $command = (new Command('foo'))->setAliases(['foo&bar'])->addUsage('--filter="a&b"');

        $this->assertStringContainsString('<usage>foo --filter="a&amp;b"</usage>', (new XmlDescriptor())->getCommandDocument($command)->saveXML());
        $this->assertStringContainsString('<usage>foo&amp;bar</usage>', (new XmlDescriptor())->getCommandDocument($command, true)->saveXML());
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
