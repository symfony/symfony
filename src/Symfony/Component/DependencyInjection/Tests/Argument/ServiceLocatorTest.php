<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Argument;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

class ServiceLocatorTest extends TestCase
{
    public function testSharedServicesAreFetchedOnce()
    {
        $calls = [];
        $factory = static function (string|false $registry, string $id) use (&$calls) {
            $calls[] = $id;

            return new \stdClass();
        };
        $locator = new ServiceLocator($factory, [
            'public' => ['services', 'public', 'getPublicService', false],
            'private' => ['privates', 'private', 'getPrivateService', false],
            'non_shared' => [false, 'non_shared', 'getNonSharedService', false],
        ]);

        $this->assertSame($locator->get('public'), $locator->get('public'));
        $this->assertSame($locator->get('private'), $locator->get('private'));
        $this->assertNotSame($locator->get('non_shared'), $locator->get('non_shared'));
        $this->assertSame(['public', 'private', 'non_shared', 'non_shared'], $calls);
        $this->assertSame(['public' => '?', 'private' => '?', 'non_shared' => '?'], $locator->getProvidedServices());
    }

    public function testSyntheticServicesCanBeReplaced()
    {
        $container = new ContainerBuilder();
        $container->register('synthetic')->setSynthetic(true)->setPublic(true);
        $container->register('locator', \ArrayObject::class)
            ->setPublic(true)
            ->setArguments([[new ServiceLocatorArgument(['synthetic' => new Reference('synthetic', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)])]]);
        $container->compile();

        $class = 'Symfony_DI_PhpDumper_Test_Locator_Synthetic';
        eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));
        $container = new $class();
        $locator = $container->get('locator')[0];

        $container->set('synthetic', $first = new \stdClass());
        $this->assertSame($first, $locator->get('synthetic'));

        $container->set('synthetic', $second = new \stdClass());
        $this->assertSame($second, $locator->get('synthetic'));
    }
}
