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
use Symfony\Component\Routing\Loader\Configurator\Traits\PrefixTrait;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class PrefixTraitTest extends TestCase
{
    public function testAddLocalizedPrefixUpdatesAliases()
    {
        $collection = new RouteCollection();
        $collection->add('app_route', new Route('/path'));
        $collection->addAlias('app_alias', 'app_route');

        $trait = new class {
            use PrefixTrait;

            public function add(RouteCollection $c, array $p)
            {
                $this->addPrefix($c, $p, false);
            }
        };

        $trait->add($collection, ['en' => '/en', 'fr' => '/fr']);

        $this->assertNull($collection->get('app_route'));

        $this->assertNotNull($collection->get('app_route.en'));
        $this->assertNotNull($collection->get('app_route.fr'));

        $this->assertNull($collection->getAlias('app_alias'), 'The original alias should be removed as its target no longer exists');

        $aliasEn = $collection->getAlias('app_alias.en');
        $this->assertNotNull($aliasEn, 'Localized alias for EN should exist');
        $this->assertEquals('app_route.en', $aliasEn->getId());

        $aliasFr = $collection->getAlias('app_alias.fr');
        $this->assertNotNull($aliasFr, 'Localized alias for FR should exist');
        $this->assertEquals('app_route.fr', $aliasFr->getId());
    }

    public function testAddLocalizedPrefixKeepsAliasDeprecations()
    {
        $collection = new RouteCollection();
        $collection->add('app_route', new Route('/path'));
        $collection->addAlias('app_alias', 'app_route')
            ->setDeprecated('foo/bar', '1.2', 'The "%alias_id%" alias is deprecated.');
        $collection->addAlias('other_alias', 'app_route');

        $trait = new class {
            use PrefixTrait;

            public function add(RouteCollection $c, array $p)
            {
                $this->addPrefix($c, $p, false);
            }
        };

        $trait->add($collection, ['en' => '/en', 'fr' => '/fr']);

        foreach (['en', 'fr'] as $locale) {
            $alias = $collection->getAlias('app_alias.'.$locale);
            $this->assertTrue($alias->isDeprecated());
            $this->assertSame([
                'package' => 'foo/bar',
                'version' => '1.2',
                'message' => \sprintf('The "app_alias.%s" alias is deprecated.', $locale),
            ], $alias->getDeprecation('app_alias.'.$locale));
            $this->assertFalse($collection->getAlias('other_alias.'.$locale)->isDeprecated());
        }
    }

    public function testAddLocalizedPrefixUpdatesAliasesOfAliases()
    {
        $collection = new RouteCollection();
        $collection->add('app_route', new Route('/path'));
        $collection->addAlias('app_alias', 'app_route');
        $collection->addAlias('old_alias', 'app_alias')
            ->setDeprecated('foo/bar', '1.2', 'The "%alias_id%" alias is deprecated.');
        $collection->addAlias('older_alias', 'old_alias');

        $trait = new class {
            use PrefixTrait;

            public function add(RouteCollection $c, array $p)
            {
                $this->addPrefix($c, $p, false);
            }
        };

        $trait->add($collection, ['en' => '/en', 'fr' => '/fr']);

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

    public function testAddLocalizedPrefixKeepsTheLocalizedPaths()
    {
        $localizedRoute = new Route('/about-us', ['_locale' => 'en', '_canonical_route' => 'about'], ['_locale' => 'en']);

        foreach ([['about.en', 'about'], ['about', 'about.en']] as $names) {
            $collection = new RouteCollection();
            foreach ($names as $name) {
                $collection->add($name, 'about' === $name ? new Route('/about') : clone $localizedRoute);
            }
            $collection->addAlias('app_alias', 'about');

            $trait = new class {
                use PrefixTrait;

                public function add(RouteCollection $c, array $p)
                {
                    $this->addPrefix($c, $p, false);
                }
            };

            $trait->add($collection, ['en' => '/en', 'fr' => '/fr']);

            $this->assertNull($collection->get('about'));
            $this->assertSame('/en/about-us', $collection->get('about.en')->getPath());
            $this->assertSame('/fr/about', $collection->get('about.fr')->getPath());
            $this->assertSame('about.en', $collection->getAlias('app_alias.en')->getId());
            $this->assertSame('about.fr', $collection->getAlias('app_alias.fr')->getId());
        }
    }
}
