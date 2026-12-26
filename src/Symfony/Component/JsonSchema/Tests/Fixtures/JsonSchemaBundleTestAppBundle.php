<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\Fixtures;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\JsonSchema\Tests\JsonSchemaBundleTestDescribingEnricher;

class JsonSchemaBundleTestAppBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->register('app.date_resolver', IriReferenceClassSchemaResolver::class)->setArguments([\DateTimeImmutable::class])->setAutoconfigured(true);
        $container->register('app.describing_enricher', JsonSchemaBundleTestDescribingEnricher::class)->setAutoconfigured(true);
    }
}
