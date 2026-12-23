<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Loader\Configurator\Traits;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Loader\Configurator\Traits\HostTrait;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class HostTraitTest extends TestCase
{
    use HostTrait;

    public function testAddLocalizedHostsUpdatesAliases()
    {
        $collection = new RouteCollection();
        $collection->add('app_route', new Route('/path'));
        $collection->addAlias('app_alias', 'app_route');
        $collection->addAlias('old_alias', 'app_route')
            ->setDeprecated('foo/bar', '1.2', 'The "%alias_id%" alias is deprecated.');

        $this->addHost($collection, ['en' => 'en.example.com', 'fr' => 'fr.example.com']);

        $this->assertNull($collection->get('app_route'));
        $this->assertNull($collection->getAlias('app_alias'));
        $this->assertNull($collection->getAlias('old_alias'));

        foreach (['en', 'fr'] as $locale) {
            $this->assertSame($locale.'.example.com', $collection->get('app_route.'.$locale)->getHost());

            $alias = $collection->getAlias('app_alias.'.$locale);
            $this->assertNotNull($alias, \sprintf('The "%s" alias should be localized', $locale));
            $this->assertSame('app_route.'.$locale, $alias->getId());
            $this->assertFalse($alias->isDeprecated());
            $this->assertSame($collection->get('app_route.'.$locale), $collection->get('app_alias.'.$locale));

            $alias = $collection->getAlias('old_alias.'.$locale);
            $this->assertNotNull($alias);
            $this->assertSame('app_route.'.$locale, $alias->getId());
            $this->assertSame(\sprintf('The "old_alias.%s" alias is deprecated.', $locale), $alias->getDeprecation('old_alias.'.$locale)['message']);
        }
    }

    public function testAddLocalizedHostsUpdatesAliasesOfAliases()
    {
        $collection = new RouteCollection();
        $collection->add('app_route', new Route('/path'));
        $collection->addAlias('app_alias', 'app_route');
        $collection->addAlias('old_alias', 'app_alias')
            ->setDeprecated('foo/bar', '1.2', 'The "%alias_id%" alias is deprecated.');
        $collection->addAlias('older_alias', 'old_alias');

        $this->addHost($collection, ['en' => 'en.example.com', 'fr' => 'fr.example.com']);

        $this->assertNull($collection->getAlias('old_alias'));
        $this->assertNull($collection->getAlias('older_alias'));

        foreach (['en', 'fr'] as $locale) {
            $this->assertSame('app_route.'.$locale, $collection->getAlias('app_alias.'.$locale)->getId());

            $alias = $collection->getAlias('old_alias.'.$locale);
            $this->assertSame('app_alias.'.$locale, $alias->getId());
            $this->assertSame(\sprintf('The "old_alias.%s" alias is deprecated.', $locale), $alias->getDeprecation('old_alias.'.$locale)['message']);

            $alias = $collection->getAlias('older_alias.'.$locale);
            $this->assertSame('old_alias.'.$locale, $alias->getId());
            $this->assertFalse($alias->isDeprecated());
        }
    }

    public function testAddLocalizedHostsKeepsAliasesOfLocalizedRoutes()
    {
        $collection = new RouteCollection();
        $route = new Route('/en/path');
        $route->setDefault('_locale', 'en');
        $collection->add('app_route.en', $route);
        $collection->addAlias('app_alias.en', 'app_route.en');

        $this->addHost($collection, ['en' => 'en.example.com']);

        $this->assertSame('en.example.com', $collection->get('app_route.en')->getHost());
        $this->assertSame('app_route.en', $collection->getAlias('app_alias.en')->getId());
    }
}
