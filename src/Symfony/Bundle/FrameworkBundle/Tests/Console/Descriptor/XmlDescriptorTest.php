<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Console\Descriptor;

use Symfony\Bundle\FrameworkBundle\Console\Descriptor\XmlDescriptor;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class XmlDescriptorTest extends AbstractDescriptorTestCase
{
    public function testDescribeContainerDeprecationsWithAmpersands()
    {
        $containerClass = uniqid('XmlDescriptorTest');
        $file = \sprintf('%s/%sDeprecations.log', sys_get_temp_dir(), $containerClass);
        file_put_contents($file, serialize([[
            'type' => \E_USER_DEPRECATED,
            'message' => 'The "Foo&Bar" class is deprecated, use "Foo&amp;Baz" instead.',
            'file' => '/path/to/R&D/file.php',
            'line' => 39,
            'trace' => [],
            'count' => 1,
        ]]));

        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $builder->setParameter('kernel.container_class', $containerClass);
        $output = new BufferedOutput();

        try {
            self::getDescriptor()->describe($output, $builder, ['deprecations' => true]);
        } finally {
            unlink($file);
        }

        $xml = $output->fetch();
        $this->assertStringContainsString('<message>The "Foo&amp;Bar" class is deprecated, use "Foo&amp;amp;Baz" instead.</message>', $xml);
        $this->assertStringContainsString('<file>/path/to/R&amp;D/file.php</file>', $xml);
    }

    protected static function getDescriptor()
    {
        return new XmlDescriptor();
    }

    protected static function getFormat()
    {
        return 'xml';
    }
}
