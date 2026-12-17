<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Translation\Bridge\Crowdin\CrowdinProviderFactory;
use Symfony\Component\Translation\Bridge\Loco\LocoProviderFactory;
use Symfony\Component\Translation\Bridge\Lokalise\LokaliseProviderFactory;
use Symfony\Component\Translation\Bridge\Phrase\PhraseProviderFactory;
use Symfony\Component\Translation\Bridge\PoEditor\PoEditorProviderFactory;
use Symfony\Component\Translation\Provider\NullProviderFactory;
use Symfony\Component\Translation\Provider\TranslationProviderCollection;
use Symfony\Component\Translation\Provider\TranslationProviderCollectionFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set('translation.provider_collection', TranslationProviderCollection::class)
            ->factory([service('translation.provider_collection_factory'), 'fromConfig'])
            ->args([
                [], // Providers
            ])

        ->set('translation.provider_collection_factory', TranslationProviderCollectionFactory::class)
            ->args([
                tagged_iterator('translation.provider_factory'),
                [], // Enabled locales
            ])

        ->set('translation.provider_factory.null', NullProviderFactory::class)
            ->tag('translation.provider_factory')

        ->set('translation.provider_factory.crowdin.http_client', HttpClientInterface::class)
            ->factory([HttpClient::class, 'create'])
            ->args([
                ['http_version' => '1.1'], // default options: HTTP/2 multiplexing would bypass the max host connections limit
                20, // max host connections
            ])
            ->call('setLogger', [service('logger')])
            ->tag('http_client.client')
            ->tag('monolog.logger', ['channel' => 'http_client'])
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('translation.provider_factory.crowdin', CrowdinProviderFactory::class)
            ->args([
                service('translation.provider_factory.crowdin.http_client'),
                service('logger'),
                param('kernel.default_locale'),
                service('translation.loader.xliff'),
                service('translation.dumper.xliff'),
            ])
            ->tag('translation.provider_factory')
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('translation.provider_factory.loco.http_client', HttpClientInterface::class)
            ->factory([HttpClient::class, 'create'])
            ->args([
                ['http_version' => '1.1'], // default options: HTTP/2 multiplexing would bypass the max host connections limit
                10, // max host connections
            ])
            ->call('setLogger', [service('logger')])
            ->tag('http_client.client')
            ->tag('monolog.logger', ['channel' => 'http_client'])
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('translation.provider_factory.loco', LocoProviderFactory::class)
            ->args([
                service('translation.provider_factory.loco.http_client'),
                service('logger'),
                service('translation.loader.xliff'),
                service('translator'),
                service('translation.dumper.xliff'),
            ])
            ->tag('translation.provider_factory')
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('translation.provider_factory.lokalise', LokaliseProviderFactory::class)
            ->args([
                service('http_client'),
                service('logger'),
                param('kernel.default_locale'),
                service('translation.loader.xliff'),
            ])
            ->tag('translation.provider_factory')
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('translation.provider_factory.phrase', PhraseProviderFactory::class)
            ->args([
                service('http_client'),
                service('logger'),
                service('translation.loader.xliff'),
                service('translation.dumper.xliff'),
                service('cache.translation.providers'),
                param('kernel.default_locale'),
            ])
            ->tag('translation.provider_factory')
            ->tag('container.remove_if_missing', ['service' => 'http_client'])

        ->set('cache.translation.providers')
            ->parent('cache.app')
            ->private()
            ->tag('cache.pool')
            ->tag('kernel.test_state', ['method' => 'clear'])
            ->tag('container.remove_if_missing', ['service' => 'cache.app'])

        ->set('translation.provider_factory.poeditor', PoEditorProviderFactory::class)
            ->args([
                service('http_client'),
                service('logger'),
                param('kernel.default_locale'),
                service('translation.loader.xliff'),
            ])
            ->tag('translation.provider_factory')
            ->tag('container.remove_if_missing', ['service' => 'http_client'])
    ;
};
